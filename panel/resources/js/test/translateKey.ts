export function translateKey(key: string, replace?: Record<string, string>) {
    return Object.entries(replace ?? {}).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );
}
