export function withInitials(fullName) {
    const [surname, ...rest] = String(fullName).trim().split(/\s+/);

    if (rest.length === 0) {
        return surname;
    }

    return `${surname} ${rest.map((part) => `${part[0].toUpperCase()}.`).join(' ')}`;
}
