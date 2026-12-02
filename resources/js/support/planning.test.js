import { afterEach, expect, it } from 'vitest';
import { canSave, onSave, parkPlanDraft, takePlanDraft, setChanges, setPossibleOrders, setRefreshingOrder, setUnresolvedOrders } from './planning';

afterEach(() => {
    onSave(null);
    setChanges(0);
    setPossibleOrders(0);
    setRefreshingOrder(false);
    setUnresolvedOrders(0);
});

it('разрешает сохранить план, даже если НПР не обновил ни одного заказа', () => {
    onSave(() => true);
    expect(canSave.value).toBe(false);
    setUnresolvedOrders(2);
    expect(canSave.value).toBe(true);
    setRefreshingOrder(true);
    expect(canSave.value).toBe(false);
    setRefreshingOrder(false);
    setPossibleOrders(1);
    expect(canSave.value).toBe(false);
});

it('возвращает ручные даты один раз для той же сессии и версии плана', () => {
    const changes = { manualSchedules: [{ productionOrderId: 7, endAt: '2026-11-13T12:00:00+05:00' }] };
    const planning = { id: 10, isMine: true };
    parkPlanDraft(10, 20, changes);
    expect(takePlanDraft(planning, 20)).toEqual({ changes });
    expect(takePlanDraft(planning, 20)).toEqual({});
});

it.each([
    [null, 20, 'сессия планирования'],
    [{ id: 11, isMine: true }, 20, 'сессия планирования'],
    [{ id: 10, isMine: true }, 21, 'версия действующего плана'],
])('отклоняет черновик с устаревшей сессией или версией плана', (planning, planId, reason) => {
    parkPlanDraft(10, 20, {});
    expect(takePlanDraft(planning, planId).error).toContain(reason);
    expect(takePlanDraft({ id: 10, isMine: true }, 20)).toEqual({});
});
