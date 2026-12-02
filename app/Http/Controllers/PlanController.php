<?php

namespace App\Http\Controllers;

use App\Models\PlanCoordinator;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\Exceptions\MissingProductivityException;
use App\Support\Exceptions\PendingManualReviewException;
use App\Support\Exceptions\SectionOutOfShiftsException;
use App\Support\Import\OrderRefreshes;
use App\Support\OneC\DepartmentSync;
use App\Support\OperationLog;
use App\Support\Planning\ClosedOrders;
use App\Support\Planning\CurrentPlan;
use App\Support\Planning\MoveRules;
use App\Support\Planning\ManualOrderSchedules;
use App\Support\Planning\StartFreeze;
use App\Support\Planning\OrderClosings;
use App\Support\Planning\PlanningLock;
use App\Support\Planning\PlanVariants;
use App\Support\Planning\PossibleOrders;
use App\Support\Planning\ProductionPlanBuilder;
use App\Support\Planning\QueuePositions;
use App\Support\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PlanController extends Controller
{
    /** Сколько дней прошлого показывает шкала: решение от 2026-08-28. */
    private const PAST_DAYS = 14;

    /** Сколько дней шкала показывает вперёд, когда плана ещё нет. */
    private const EMPTY_DAYS = 30;

    /** Запас справа от последнего заказа плана. */
    private const TAIL_DAYS = 7;

    private const STALE_PLAN = 'План уже неактуален: его сменили, пока экран был открыт';

    private const STALE_VARIANT = 'Вариант устарел: план изменился после его сохранения';

    /** Начало сообщения, когда 1С не приняла переносы: дальше — по заказу. */
    private const ONE_C_REFUSED = 'План не сохранён: 1С не приняла изменения. Устраните причины и сохраните ещё раз.';

    private const POSSIBLE_IN_SAVE = 'Сохранение плана с возможным заказом невозможно — уберите возможные заказы с экрана';

    private const POSSIBLE_IN_VARIANT = 'В варианте есть возможный заказ: пока заказа нет, согласовать и утвердить вариант нельзя';

    /**
     * Диаграмма: действующий план либо вариант, открытый по ссылке.
     *
     * Вариант показывается тем же экраном — это и есть «состояние диаграммы по
     * ссылке» из пункта 5 задания, а не отдельная страница со списком.
     */
    public function show(
        Request $request,
        DepartmentMap $departments,
        StartFreeze $freeze,
        ?ProductionPlan $variant = null
    ): Response {
        $current = ProductionPlan::where('is_current', true)->first();
        $plan = $variant ?? $current;

        // Текущий план движется вслед за сегодняшним днём уже при просмотре,
        // включая снимки, сохранённые до установки этого изменения.
        // Исторические варианты остаются неизменными. Записи в БД здесь нет.
        if ($variant === null && $plan !== null) {
            $plan->contents_plan = app(\App\Support\Planning\PlanRollover::class)->apply($plan->contents_plan);
        }
        $lines = collect($plan?->contents_plan ?? [])->values();
        $distributionId = $departments->distributionSection()->id;

        return Inertia::render('BasePlan', [
            'workshops' => $this->workshops($departments),
            'timeline' => $this->timeline($plan),
            'orders' => $this->placed($lines, $distributionId),
            'unallocated' => $this->unallocated($lines, $distributionId),
            // Нужен фронту, чтобы вернуть заказ в колонку нераспределённых.
            'distributionSectionId' => $distributionId,
            'productivityMode' => app(\App\Support\Planning\ProductivityModeSetting::class)->current()->value,
            // Участки, куда пускают только заказы своего типа (`MoveRules`).
            'typedSections' => [
                'embroidery' => $departments->sectionOf(DepartmentMap::EMBROIDERY_TARGET)->id,
                'logo' => $departments->sectionOf(DepartmentMap::LOGO_TARGET)->id,
                'closed' => app(\App\Support\Planning\SectionProductivity::class)->closedExtraIds()
            ],
            // С каким действующим планом открыт экран: с этим id уходит каждый
            // перенос, и сервер отбивает работу по плану, который уже сменили.
            'currentPlanId' => $current?->id,
            // Заказы плана, изменённые в 1С: у них в меню «Обновить заказ из 1С».
            'changedOrderIds' => $this->changedOrderIds(),
            'changedOrders' => $request->user()->can('planPlan') ? app(\App\Support\Import\OneCChangedOrders::class)->all() : [],
            'frozenOrderIds' => $freeze->frozenIds($plan?->contents_plan ?? [], CarbonImmutable::now()),
            'variant' => $variant === null ? null : $this->variantState($variant, $current, $request)
        ]);
    }

    /**
     * «Согласен»: менеджер ставит отметку на чужом варианте (п. 6 задания).
     *
     * Отметку ставит только тот, кого в согласующие записали при сохранении
     * варианта. Повторное нажатие ничего не меняет: время первой отметки —
     * это факт, и переписывать его нечем.
     */
    public function agree(Request $request, ProductionPlan $variant, PlanVariants $variants): RedirectResponse
    {
        return $this->markAgreement($request, $variant, $request->user(), $variants);
    }

    /**
     * «Отметить за него»: НОП ставит отметку за менеджера — подменяет его в
     * отпуске (решения пользователя 2026-09-22, 2026-09-30). Кто поставил,
     * записывается и виден в шапке варианта и в истории согласований.
     */
    public function agreeFor(Request $request, ProductionPlan $variant, User $user, PlanVariants $variants): RedirectResponse
    {
        if (! $request->user()->isSalesHead()) {
            abort(403, 'Отмечать за другого может только начальник отдела продаж');
        }

        return $this->markAgreement($request, $variant, $user, $variants);
    }

    /**
     * Отметку ставит только тот, кого в согласующие записали при сохранении
     * варианта. Повторное нажатие ничего не меняет: время первой отметки —
     * это факт, и переписывать его нечем.
     */
    private function markAgreement(Request $request, ProductionPlan $variant, User $for, PlanVariants $variants): RedirectResponse
    {
        $row = $variant->coordinators()
            ->where('user_id', $for->id)
            ->first();

        if ($row === null) {
            abort(403, 'Этот вариант согласовывают другие');
        }

        if ($this->isStale($variant)) {
            return back()->withErrors(['variant' => self::STALE_VARIANT]);
        }

        if ($this->hasPossible($variant)) {
            return back()->withErrors(['variant' => self::POSSIBLE_IN_VARIANT]);
        }

        if (ProductionOrder::query()
            ->whereIn('id', collect($variant->contents_plan)->pluck('productionOrderId'))
            ->where('approved_by_sales_head', false)->exists()) {
            return back()->withErrors(['variant' => 'В варианте есть заказы без утверждения начальником отдела продаж. Пересоберите план.']);
        }

        $variants->mark($row, $request->user());

        return back();
    }

    /**
     * «Утвердить как основной» — решение начальника производства (п. 8).
     *
     * Условие из задания: он смотрит, что **все** менеджеры согласны. Пока
     * кто-то не отметился, вариант не утверждается — несогласие в том и
     * состоит, что отметку не ставят.
     *
     * Раскладка варианта записывается самим заказам: план собирается из них
     * заново, когда в него добавляют новые, и без этого предложение менеджера
     * потерялось бы при первой же пересборке.
     */
    public function approve(
        Request $request,
        ProductionPlan $variant,
        CurrentPlan $current,
        DepartmentSync $oneC
    ): RedirectResponse {
        if ($variant->is_current) {
            return back()->withErrors(['variant' => 'Этот план и так действующий']);
        }

        if ($this->isStale($variant)) {
            return back()->withErrors(['variant' => self::STALE_VARIANT]);
        }

        // Решение пользователя 2026-09-24: «нельзя утвердить несуществующий
        // заказ… пока заказа нет — его нет».
        if ($this->hasPossible($variant)) {
            return back()->withErrors(['variant' => self::POSSIBLE_IN_VARIANT]);
        }

        if (ProductionOrder::query()
            ->whereIn('id', collect($variant->contents_plan)->pluck('productionOrderId'))
            ->where('approved_by_sales_head', false)->exists()) {
            return back()->withErrors(['variant' => 'В варианте есть заказы без утверждения начальником отдела продаж. Пересоберите план.']);
        }

        $waiting = $variant->coordinators()
            ->whereNull('approved_at')
            ->with('coordinator')
            ->get();

        if ($waiting->isNotEmpty()) {
            return back()->withErrors([
                'variant' => 'Согласились не все, ждут отметки: '
                    . $waiting->map(fn (PlanCoordinator $row) => $row->coordinator->name)->implode(', ')
            ]);
        }

        $orders = $this->variantOrders($variant);

        // Заказы, которые вариант переносит, — сразу в 1С (п. 8 задания). 1С
        // отказала хоть по одному — вариант не утверждается (решение
        // пользователя 2026-09-27).
        $refusals = $oneC->write($this->moved($orders));

        if ($refusals !== []) {
            app(OperationLog::class)->event('plan.variant.rejected', ['plan_id' => $variant->id,
                'reason' => 'onec_refused', 'refusals_count' => count($refusals),
                'onec_may_have_changes' => true], 'warning');
            return back()->withErrors(['variant' => self::ONE_C_REFUSED . ' ' . implode('; ', $refusals)]);
        }

        app(OperationLog::class)->transaction(function () use ($variant, $request, $current, $orders) {
            $orders->each->save();

            $current->promote($variant, $request->user());
        }, ['plan_id' => $variant->id, 'user_id' => $request->user()->id]);

        app(OperationLog::class)->event('plan.variant.approved', ['plan_id' => $variant->id,
            'user_id' => $request->user()->id]);

        return redirect()->route('plan.show');
    }

    /**
     * Раскладка варианта на заказах: участок и место в очереди — пока в памяти.
     * Сохраняются заказы только после того, как 1С приняла переносы.
     *
     * @return EloquentCollection<int, ProductionOrder>
     */
    private function variantOrders(ProductionPlan $variant): EloquentCollection
    {
        $lines = collect($variant->contents_plan);

        $orders = ProductionOrder::query()
            ->whereIn('id', $lines->pluck('productionOrderId'))
            ->get()
            ->keyBy('id');

        foreach ($lines as $line) {
            $order = $orders->get($line['productionOrderId'] ?? null);

            if ($order === null) {
                continue;
            }

            $order->workshop_section_id = $line['workshopSectionId'];
            // Номера очереди шагом 10 — как при вставке заказа руками.
            $order->queue_position = $line['position'] === null ? null : $line['position'] * 10;
        }

        return $orders;
    }

    /**
     * Заказы, у которых сохранение меняет участок: только их и пишем в 1С.
     *
     * Перенос между доп. участком и основным участком того же цеха (Парадка ↔
     * Основной цех Ленинского, Поток ↔ Трикотаж Коркино) в 1С не пишется:
     * подразделение там одно и то же. Так и закрытый доп. участок, чьи заказы
     * сборка сама перенесла на основной, не требует 1С при сохранении.
     *
     * @param  Collection<int, ProductionOrder>  $orders  ещё не сохранённые
     * @return Collection<int, ProductionOrder>
     */
    private function moved(Collection $orders): Collection
    {
        $mains = app(DepartmentMap::class)->extraSewingMains();
        $home = fn (?int $sectionId) => $mains[$sectionId] ?? $sectionId;

        app(OperationLog::class)->event('plan.orders.selection', ['orders_considered' => $orders->count(),
            'section_changes' => $orders->filter(fn (ProductionOrder $order) => $order->isDirty('workshop_section_id'))->count()]);

        return $orders
            ->filter(function (ProductionOrder $order) use ($home) {
                $changed = $order->isDirty('workshop_section_id');
                if (! $changed) {
                    return false;
                }
                $internal = $order->isInternal();
                $sameDepartment = $home($order->getOriginal('workshop_section_id')) === $home($order->workshop_section_id);
                app(OperationLog::class)->event('plan.order.decision', [
                    'order_id' => $order->id,
                    'section_before' => $order->getOriginal('workshop_section_id'),
                    'section_target' => $order->workshop_section_id,
                    'reason' => $internal ? 'internal_order' : ($sameDepartment ? 'same_department' : 'write_required'),
                ]);

                return ! $internal && ! $sameDepartment;
            })
            ->values();
    }

    /**
     * Шапка варианта: чей он, кто уже согласился и могу ли согласиться я.
     *
     * @return array<string, mixed>
     */
    private function variantState(ProductionPlan $variant, ?ProductionPlan $current, Request $request): array
    {
        $variant->loadMissing(['author', 'coordinators.coordinator', 'coordinators.markedBy']);

        $mine = $variant->coordinators->firstWhere('user_id', $request->user()?->id);
        $stale = ! $variant->is_current && $variant->base_plan_id !== $current?->id;
        $possible = $this->hasPossible($variant);

        return [
            'id' => $variant->id,
            'title' => $variant->plan_title,
            'authorName' => $variant->author?->name,
            'createdAt' => $variant->created_at?->format('d.m.Y H:i'),
            'isCurrent' => (bool) $variant->is_current,
            'isStale' => $stale,
            'hasPossible' => $possible,
            // Согласующие — снимок состава, сделанный при сохранении варианта.
            'canAgree' => ! $stale && ! $possible && $mine !== null && $mine->approved_at === null,
            // НОП отмечает за менеджеров, которые ещё не отметились.
            'canAgreeFor' => ! $stale && ! $possible && (bool) $request->user()?->isSalesHead(),
            'iAgreed' => $mine !== null && $mine->approved_at !== null,
            'agreedCount' => $variant->coordinators->whereNotNull('approved_at')->count(),
            // Утверждает начальник производства, и только когда согласны все.
            'canApprove' => $request->user()?->can('planPlan')
                && ! $variant->is_current
                && ! $stale
                && ! $possible
                && $variant->coordinators->whereNull('approved_at')->isEmpty(),
            'coordinators' => $variant->coordinators
                ->map(fn (PlanCoordinator $row) => [
                    'userId' => $row->user_id,
                    'name' => $row->coordinator->name,
                    'agreed' => $row->approved_at !== null,
                    'agreedAt' => $row->approved_at?->format('d.m H:i'),
                    'markedByName' => $row->isMarkedByOther() ? $row->markedBy?->name : null
                ])
                ->values()
                ->all()
        ];
    }

    /**
     * Пересчёт раскладки под перетаскивание, без записи в базу.
     *
     * Переносы применяются к заказам в памяти: пока начальник производства не
     * нажал «Сохранить план», в базе не меняется ничего, и «Выйти без
     * сохранения» действительно ничего не оставляет.
     */
    public function preview(
        Request $request,
        ProductionPlanBuilder $builder,
        DepartmentMap $departments,
        PossibleOrders $possibleOrders,
        OrderClosings $closer,
        PlanningLock $lock,
        ClosedOrders $closedOrders,
        OrderRefreshes $refresher,
        StartFreeze $freeze
    ): JsonResponse {
        $moves = $this->moves($request);
        $possible = $possibleOrders->fromRequest($request);
        $closings = $closer->fromRequest($request);
        $refreshes = $refresher->fromRequest($request);
        $manual = app(ManualOrderSchedules::class)->fromRequest($request);

        if ($manual !== [] && (! $request->user()->can('planPlan') || ! $closer->allowedFor($request->user(), $lock))) {
            return response()->json(['message' => 'Ручные даты можно менять только в своём режиме планирования'], 403);
        }

        if ($closings->isNotEmpty() && ! $closer->allowedFor($request->user(), $lock)) {
            return response()->json(['message' => 'Закрыть заказ можно только в режиме планирования'], 403);
        }

        if ($refreshes->isNotEmpty() && ! $closer->allowedFor($request->user(), $lock)) {
            return response()->json(['message' => 'Обновить заказ из 1С можно только в режиме планирования'], 403);
        }

        $plan = ProductionPlan::where('is_current', true)->first();

        if ($plan === null) {
            return response()->json(['message' => 'Действующего плана нет — планировать нечего'], 422);
        }

        if ($this->staleScreen($request, $plan)) {
            return response()->json(['message' => self::STALE_PLAN, 'stale' => true], 409);
        }

        $moment = CarbonImmutable::now();

        // Сдвиги считаются против плана без переносов, собранного от того же
        // момента: сохранённый JSON собран раньше, и против него сдвинутыми
        // оказались бы все заказы — на время, прошедшее с сохранения. Основа —
        // и без обновлений из 1С: НПР должен видеть, кого подвинул изменённый
        // заказ (решение пользователя 2026-09-30).
        try {
            $baseline = $builder->build($this->planOrders($plan, collect()), $moment);
        } catch (MissingProductivityException | PendingManualReviewException | SectionOutOfShiftsException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $read = $refresher->read($refreshes);

        // Пересчитывается ровно тот набор заказов, который стоит в плане.
        // Заказы, приехавшие из 1С после его сохранения, сюда не попадают: их
        // в план заводит начальник производства отдельным действием.
        try {
            [$contents, $closedAt, $acceptedManual] = $refresher->dryRun($read, function () use ($plan, $moves, $closer, $closings, $builder, $moment, $possible, $refresher, $read, $manual) {
                $orders = $this->planOrders($plan, $moves, $refresher->orderIds($read));
                $closedAt = $closer->closedAt($orders, $closings);
                $open = $this->withoutClosed($orders, $closedAt);
                $queueStarts = $closer->queueStarts($plan, $closedAt);
                [$contents, $accepted] = app(ManualOrderSchedules::class)->buildDraft(
                    $open, $manual, $refresher->orderIds($read),
                    fn ($draft) => $builder->build($draft, $moment, $possible, $queueStarts)
                );

                return [$contents, $closedAt, $accepted];
            });
        } catch (MissingProductivityException | PendingManualReviewException | SectionOutOfShiftsException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        if ($freeze->appliesTo($request->user())) {
            $refusal = $freeze->refusal(
                $freeze->frozenIds($baseline, $moment, $refresher->orderIds($read)),
                $moves,
                $contents
            );

            if ($refusal !== null) {
                return response()->json(['message' => $refusal], 422);
            }
        }

        $lines = collect($contents)->values();
        $distributionId = $departments->distributionSection()->id;

        return response()->json([
            'orders' => $this->placed($lines, $distributionId),
            'unallocated' => $this->unallocated($lines, $distributionId),
            'frozenOrderIds' => $freeze->frozenIds($baseline, $moment),
            'shifted' => $this->shifted($baseline, $contents),
            'productivityMode' => app(\App\Support\Planning\ProductivityModeSetting::class)->current()->value,
            'closed' => $closedOrders->pending($plan->contents_plan, $closedAt, $request->user()),
            // Что НПР увидел обновлённым: с этими отпечатками уйдёт сохранение.
            'refreshed' => $refresher->seen($read),
            'manualSchedules' => $acceptedManual
        ]);
    }

    /**
     * Закрытые заказы за дни, открытые на экране: экран дозапрашивает их при
     * прокрутке (решение пользователя 2026-09-30).
     */
    public function closed(Request $request, ClosedOrders $closedOrders): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']
        ]);

        return response()->json([
            'closed' => $closedOrders->between(CarbonImmutable::parse($data['from']), CarbonImmutable::parse($data['to']))
        ]);
    }

    /**
     * «Сохранить как вариант»: предложение менеджера, сохранённое ссылкой.
     *
     * Пункт 5 задания: любой менеджер может переставить заявки и сохранить
     * состояние диаграммы в виде ссылки. Действующий план при этом не
     * меняется — вариант станет основным только рукой начальника
     * производства (пункт 8).
     */
    public function variant(
        Request $request,
        ProductionPlanBuilder $builder,
        PlanVariants $variants,
        PossibleOrders $possibleOrders,
        StartFreeze $freeze
    ): JsonResponse {
        $moves = $this->moves($request);
        $possible = $possibleOrders->fromRequest($request);

        if ($request->input('manualSchedules', []) !== []) {
            return response()->json(['message' => 'Ручные даты фиксируются через «Сохранить план». Сначала сохраните план.'], 422);
        }

        $plan = ProductionPlan::where('is_current', true)->first();

        if ($plan === null) {
            return response()->json(['message' => 'Действующего плана нет — не с чего снимать вариант'], 422);
        }

        if ($this->staleScreen($request, $plan)) {
            return response()->json(['message' => self::STALE_PLAN, 'stale' => true], 409);
        }

        $orders = $this->planOrders($plan, $moves);
        $moment = CarbonImmutable::now();

        try {
            $contents = $builder->build($orders, $moment, $possible);
        } catch (MissingProductivityException | PendingManualReviewException | SectionOutOfShiftsException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        // Основа пересобирается без переносов от того же момента, что и
        // вариант: сравнивать с утренним JSON нельзя — очереди начинаются от
        // текущего момента, и за день у всех заказов сдвинулись бы даты.
        $baseline = $builder->build($this->planOrders($plan, collect()), $moment);

        if ($freeze->appliesTo($request->user())) {
            $refusal = $freeze->refusal($freeze->frozenIds($baseline, $moment), $moves, $contents);

            if ($refusal !== null) {
                return response()->json(['message' => $refusal], 422);
            }
        }

        $variant = $variants->store($this->marked($baseline, $contents, $moves), $request->user());

        return response()->json([
            'planId' => $variant->id,
            'planTitle' => $variant->plan_title,
            'url' => route('plan.variant.show', $variant),
            // Кому предстоит согласовать вариант: список виден сразу, чтобы
            // автор понимал, чьей отметки ждать.
            'coordinators' => $variant->coordinators()
                ->with('coordinator')
                ->get()
                ->map(fn (PlanCoordinator $row) => [
                    'name' => $row->coordinator->name,
                    'agreed' => $row->approved_at !== null
                ])
                ->all()
        ]);
    }

    /**
     * «Сохранить план»: новая действующая версия.
     *
     * По постановке начальник производства никого не спрашивает — сохранение и
     * есть утверждение. Переносы при этом записываются самим заказам: план
     * собирается из заказов заново, когда в него добавляют новые, и без этого
     * ручная раскладка потерялась бы при первой же пересборке.
     */
    public function save(
        Request $request,
        ProductionPlanBuilder $builder,
        DepartmentMap $departments,
        CurrentPlan $current,
        DepartmentSync $oneC,
        OrderClosings $closer,
        OrderRefreshes $refresher,
        StartFreeze $freeze
    ): JsonResponse {
        $moves = $this->moves($request);
        $closings = $closer->fromRequest($request);
        $refreshes = $refresher->fromRequest($request);
        $manual = app(ManualOrderSchedules::class)->fromRequest($request);

        app(OperationLog::class)->event('plan.save.validated', [
            'user_id' => $request->user()->id,
            'base_plan_id' => $request->filled('basePlanId') ? $request->integer('basePlanId') : null,
            // Laravel сохраняет дополнительные ключи вложенного массива: берём только разрешённые.
            'moves' => $moves->map(fn (array $move) => \Illuminate\Support\Arr::only($move,
                ['productionOrderId', 'workshopSectionId', 'position']))->values()->all(),
            'closings_count' => $closings->count(),
            'refreshes_count' => $refreshes->count(),
        ]);

        // Возможного заказа в действующем плане не бывает (решение
        // пользователя 2026-09-24): пока он на экране, план не сохраняется.
        if ($request->input('possibleOrders', []) !== []) {
            return response()->json(['message' => self::POSSIBLE_IN_SAVE], 422);
        }

        $plan = ProductionPlan::where('is_current', true)->first();

        if ($plan === null) {
            return response()->json(['message' => 'Действующего плана нет — сохранять нечего'], 422);
        }

        if ($this->staleScreen($request, $plan)) {
            return response()->json(['message' => self::STALE_PLAN, 'stale' => true], 409);
        }

        // Обновлённые заказы читаются из 1С заново: изменились снова после
        // пересчёта — план не сохраняется, НПР обновляет их ещё раз (решение
        // пользователя 2026-09-30, вариант «а»).
        $read = $refresher->read($refreshes);
        $changedAgain = $refresher->changedAgain($read);

        if ($changedAgain !== []) {
            return response()->json([
                'message' => 'План не сохранён: заказ снова изменён в 1С — обновите его ещё раз: '
                    . implode(', ', $changedAgain)
            ], 422);
        }

        $compute = function () use ($plan, $moves, $closer, $closings, $builder, $refresher, $read, $manual) {
            $orders = $this->planOrders($plan, $moves, $refresher->orderIds($read));
            $closedAt = $closer->closedAt($orders, $closings);
            $open = $this->withoutClosed($orders, $closedAt);
            $queueStarts = $closer->queueStarts($plan, $closedAt);
            $moment = CarbonImmutable::now();
            [$contents] = app(ManualOrderSchedules::class)->buildDraft(
                $open, $manual, $refresher->orderIds($read),
                fn ($draft) => $builder->build($draft, $moment, [], $queueStarts)
            );

            return [
                $orders,
                $open,
                $contents,
                $closedAt
            ];
        };

        // Первый расчёт — без записи: нужен список переносов для 1С, а 1С
        // пишется до сохранения плана, и откатить её нельзя.
        try {
            [, $open, $planned] = $refresher->dryRun($read, $compute);
        } catch (MissingProductivityException | PendingManualReviewException | SectionOutOfShiftsException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        if ($freeze->appliesTo($request->user())) {
            $moment = CarbonImmutable::now();
            $refusal = $freeze->refusal(
                $freeze->frozenIds(
                    $builder->build($this->planOrders($plan, collect()), $moment),
                    $moment,
                    $refresher->orderIds($read)
                ),
                $moves,
                $planned
            );

            if ($refusal !== null) {
                return response()->json(['message' => $refusal], 422);
            }
        }

        // Перенесённые заказы — сразу в 1С (п. 2 задания). Отказ хоть по одному —
        // план не сохраняется: НПР видит причины, договаривается с менеджером и
        // жмёт «Сохранить» снова (решение пользователя 2026-09-27). Закрытые не
        // пишутся: «Заказ исполнен» в 1С ставит бухгалтер.
        foreach ($moves->pluck('productionOrderId')->unique() as $requestedId) {
            $order = $open->firstWhere('id', $requestedId);
            if ($order === null || ! $order->isDirty('workshop_section_id')) {
                app(OperationLog::class)->event('plan.order.decision', [
                    'order_id' => $requestedId,
                    'reason' => $order === null ? 'not_in_open_plan' : 'section_unchanged',
                ]);
            }
        }
        $refusals = $oneC->write($this->moved($open));

        if ($refusals !== []) {
            app(OperationLog::class)->event('plan.save.rejected', ['reason' => 'onec_refused',
                'refusals_count' => count($refusals), 'onec_may_have_changes' => true], 'warning');
            return response()->json(['message' => self::ONE_C_REFUSED, 'refusals' => $refusals], 422);
        }

        // Обновление заказов из 1С и сохранение плана — одной транзакцией: без
        // сохранённого плана заказ остаётся старым.
        [$saved, $contents] = app(OperationLog::class)->transaction(function () use ($request, $current, $closer, $plan, $refresher, $read, $compute) {
            $refresher->apply($read);

            [$orders, $open, $contents, $closedAt] = $compute();

            $closer->record($plan, $orders, $closedAt, $request->user());

            // Ручная раскладка живёт на самих заказах: план собирается из них
            // заново, и без этого переносы потерялись бы при первой пересборке.
            $open->each->save();

            $saved = $current->replaceWith(
                $contents,
                $request->user(),
                'План от ' . now()->format('d.m.Y H:i')
            );

            return [$saved, $contents];
        }, ['previous_plan_id' => $plan->id, 'user_id' => $request->user()->id]);

        app(OperationLog::class)->event('plan.saved', ['previous_plan_id' => $plan->id,
            'plan_id' => $saved->id, 'user_id' => $request->user()->id]);

        $lines = collect($contents)->values();
        $distributionId = $departments->distributionSection()->id;

        return response()->json([
            'planId' => $saved->id,
            'planTitle' => $saved->plan_title,
            'changedOrders' => app(\App\Support\Import\OneCChangedOrders::class)->all(),
            'orders' => $this->placed($lines, $distributionId),
            'unallocated' => $this->unallocated($lines, $distributionId),
            'changedOrderIds' => $this->changedOrderIds(),
            'frozenOrderIds' => $freeze->frozenIds($contents, CarbonImmutable::now())
        ]);
    }

    /**
     * Заказы, изменённые в 1С и ждущие НПР, вместе с их «выш»/«лог»: обновить
     * можно, щёлкнув по любому из них.
     *
     * @return int[]
     */
    private function changedOrderIds(): array
    {
        $marked = ProductionOrder::query()->inWork()->whereNotNull('onec_changed_at')->pluck('id');

        return $marked
            ->merge(ProductionOrder::query()->inWork()->whereIn('parent_order_id', $marked)->pluck('id'))
            ->values()
            ->all();
    }

    /**
     * Пометки правок менеджера прямо в раскладке варианта (п. 5 задания).
     *
     * Решение пользователя 2026-09-24: ничего не вычислять при просмотре —
     * пометки лежат в JSON варианта. Перенесённый менеджером заказ — это
     * `movedByAuthor`; заказ, который не трогали, но у которого из-за чужого
     * переноса сдвинулась готовность против плана-основы, — `shiftedFromBase`.
     *
     * @param  array<string, array<string, mixed>>  $base
     * @param  array<string, array<string, mixed>>  $contents
     * @param  Collection<int, array<string, mixed>>  $moves
     * @return array<string, array<string, mixed>>
     */
    private function marked(array $base, array $contents, Collection $moves): array
    {
        $moved = $moves->pluck('productionOrderId')->map(fn ($id) => (string) $id)->flip();

        foreach ($contents as $key => $line) {
            if ($line['isPossible'] ?? false) {
                $contents[$key]['movedByAuthor'] = false;
                $contents[$key]['shiftedFromBase'] = false;

                continue;
            }

            $isMoved = $moved->has((string) $key);

            $contents[$key]['movedByAuthor'] = $isMoved;
            $contents[$key]['shiftedFromBase'] = ! $isMoved
                && ($base[$key]['readyAt'] ?? null) !== ($line['readyAt'] ?? null);
        }

        return $contents;
    }

    /**
     * В варианте есть возможный заказ — такой вариант только показывают:
     * согласовать и утвердить несуществующий заказ нельзя.
     */
    private function hasPossible(ProductionPlan $variant): bool
    {
        return collect($variant->contents_plan)->contains(fn (array $line) => $line['isPossible'] ?? false);
    }

    /**
     * Экран открыт с планом, который уже сменили: переносы по нему не
     * принимаются (решение пользователя 2026-09-24).
     */
    private function staleScreen(Request $request, ProductionPlan $current): bool
    {
        return (int) $request->input('basePlanId') !== $current->id;
    }

    /**
     * Вариант снят не с действующего плана: утвердить его — значит молча
     * затереть то, что сохранили после него. Отменяет запись от 2026-09-09
     * «забудь про протух».
     */
    private function isStale(ProductionPlan $variant): bool
    {
        $current = ProductionPlan::where('is_current', true)->value('id');

        return ! $variant->is_current && $variant->base_plan_id !== $current;
    }

    /**
     * Заказы плана с применёнными переносами; в базу они пока не записаны.
     *
     * @param  Collection<int, array<string, mixed>>  $moves
     * @return EloquentCollection<int, ProductionOrder>
     */
    /**
     * @param  EloquentCollection<int, ProductionOrder>  $orders
     * @param  array<int, CarbonImmutable>  $closedAt
     * @return EloquentCollection<int, ProductionOrder>
     */
    private function withoutClosed(EloquentCollection $orders, array $closedAt): EloquentCollection
    {
        return $orders->reject(fn (ProductionOrder $order) => isset($closedAt[$order->id]))->values();
    }

    /**
     * @param  int[]  $extraIds  заказы, обновлённые из 1С: у пошивного могли
     *                           появиться «выш» или «лог», которых в плане нет
     */
    private function planOrders(ProductionPlan $plan, Collection $moves, array $extraIds = []): EloquentCollection
    {
        $orders = ProductionOrder::query()
            ->whereIn('id', [...array_keys($plan->contents_plan), ...$extraIds])
            ->inWork()
            ->get();

        $rules = app(MoveRules::class);

        foreach ($moves as $move) {
            $order = $orders->firstWhere('id', $move['productionOrderId']);
            $refusal = $order === null ? null : $rules->refusal($order, (int) $move['workshopSectionId']);

            if ($refusal !== null) {
                throw ValidationException::withMessages(['moves' => $refusal]);
            }
        }

        // Переносы применяются по одному, в том порядке, в каком их делал НПР:
        // место каждого экран считал по раскладке после предыдущих.
        (new QueuePositions())->apply($orders, $moves);

        return $orders;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function moves(Request $request): Collection
    {
        return collect($request->validate([
            'basePlanId' => ['present', 'nullable', 'integer'],
            'moves' => ['present', 'array'],
            'moves.*.productionOrderId' => ['required', 'integer'],
            'moves.*.workshopSectionId' => ['required', 'integer', 'exists:workshop_sections,id'],
            // Место в очереди участка; без него заказ встаёт по своей дате.
            'moves.*.position' => ['nullable', 'integer', 'min:0']
        ])['moves']);
    }

    /**
     * Заказы, стоящие в очередях участков: они и рисуются столбиками.
     *
     * @param  Collection<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function placed(Collection $lines, int $distributionId): array
    {
        return $lines
            ->reject(fn (array $line) => $line['workshopSectionId'] === $distributionId)
            ->values()
            ->all();
    }

    /**
     * На сколько сдвинулась готовность заказов после переноса.
     *
     * Это и есть предупреждение из постановки: начальник производства видит,
     * кого он подвинул, до того как сохранит план.
     *
     * @param  array<string, array<string, mixed>>  $before
     * @param  array<string, array<string, mixed>>  $after
     * @return array<int, array<string, mixed>>
     */
    private function shifted(array $before, array $after): array
    {
        $rows = [];

        foreach ($after as $key => $line) {
            $was = $before[$key]['readyAt'] ?? null;
            $now = $line['readyAt'] ?? null;

            if ($was === null || $now === null || $was === $now) {
                continue;
            }

            $rows[] = [
                // По id экран помечает сдвинутый заказ на диаграмме.
                'productionOrderId' => $line['productionOrderId'],
                'orderNumber' => $line['orderNumber'],
                'name' => $line['item']['name'] ?? null,
                'was' => $was,
                'now' => $now,
                'days' => round(
                    CarbonImmutable::parse($was)->diffInDays(CarbonImmutable::parse($now), false),
                    1
                )
            ];
        }

        usort($rows, fn (array $first, array $second) => abs($second['days']) <=> abs($first['days']));

        return $rows;
    }

    /**
     * Заказы, по которым исполнитель ещё не выбран.
     *
     * Это участок «Распределение»: строкой диаграммы он не показывается, его
     * заказы лежат отдельной колонкой, откуда начальник производства
     * перетаскивает их на участки. Порядок — по желаемому сроку готовности,
     * ближайший сверху; заказы без срока уходят вниз.
     *
     * @param  Collection<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function unallocated(Collection $lines, int $distributionId): array
    {
        return $lines
            ->filter(fn (array $line) => $line['workshopSectionId'] === $distributionId)
            ->sortBy(fn (array $line) => $line['desiredReadyAt'] ?? '9999-12-31')
            ->values()
            ->all();
    }

    /**
     * Границы шкалы: прошлое фиксировано, будущее — по последнему заказу плана.
     *
     * Окно диаграммы («День / Неделя / Месяц») строит фронт сам, а отсюда он
     * берёт то, чего в браузере знать неоткуда: сегодняшнюю дату и текущий
     * момент по часам сервера — иначе линия «сейчас» уехала бы на часовой пояс
     * машины пользователя, — и часы смены из настройки.
     *
     * @return array<string, mixed>
     */
    private function timeline(?ProductionPlan $plan): array
    {
        $today = CarbonImmutable::today();

        $lastReadyAt = collect($plan?->contents_plan ?? [])
            ->pluck('readyAt')
            ->filter()
            ->max();

        $to = $lastReadyAt === null
            ? $today->addDays(self::EMPTY_DAYS)
            : CarbonImmutable::parse($lastReadyAt)->addDays(self::TAIL_DAYS);

        return [
            'from' => $today->subDays(self::PAST_DAYS)->format('Y-m-d'),
            'to' => $to->max($today->addDays(self::EMPTY_DAYS))->format('Y-m-d'),
            'today' => $today->format('Y-m-d'),
            'now' => CarbonImmutable::now()->toIso8601String(),
            'shift' => $this->shift()
        ];
    }

    /**
     * Часы смены: те же, по которым считается план — день на шкале во всех
     * режимах показывается только ими (решение пользователя 2026-10-02).
     *
     * @return array<string, int>
     */
    private function shift(): array
    {
        return ['from' => WorkShift::from(), 'to' => WorkShift::to()];
    }

    /**
     * Строки диаграммы: семь рабочих участков, сгруппированных по цехам.
     *
     * «Распределение» сюда не входит — нераспределённые заказы живут в своей
     * колонке справа, а не строкой в сетке.
     *
     * @return array<int, array<string, mixed>>
     */
    private function workshops(DepartmentMap $departments): array
    {
        return $this->sections($departments)
            ->groupBy('workshop_id')
            ->map(fn (Collection $sections) => [
                'id' => $sections->first()->workshop->id,
                'name' => $sections->first()->workshop->name,
                'sections' => $sections->map(fn (WorkshopSection $section) => [
                    'id' => $section->id,
                    'name' => $section->short_name ?? $section->name,
                    'fullName' => $section->name
                ])->values()->all()
            ])
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, WorkshopSection>
     */
    private function sections(DepartmentMap $departments): Collection
    {
        return WorkshopSection::query()
            ->whereIn('id', $departments->workingSections()->pluck('id'))
            ->with('workshop')
            ->get()
            ->sortBy(fn (WorkshopSection $section) => [
                $section->workshop->sort_order,
                $section->sort_order
            ])
            ->values();
    }
}
