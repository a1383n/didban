export function availability(healthy: number, total: number) {
    return total > 0 ? ((healthy / total) * 100).toFixed(2) + '%' : 'No data';
}
export function agentState(
    agent: {
        revoked: boolean;
        enabled: boolean;
        seen: string | null;
        offline: boolean;
    },
    now = Date.now(),
) {
    if (agent.revoked) {
        return 'Revoked';
    }
    if (!agent.enabled) {
        return 'Disabled';
    }
    if (!agent.seen) {
        return 'Pending';
    }
    const elapsed = now - Date.parse(agent.seen.replace(' ', 'T') + 'Z');
    return agent.offline || elapsed >= 90000
        ? 'Offline'
        : elapsed >= 60000
          ? 'Stale'
          : 'Online';
}
export function duration(start: string, end: string | null) {
    const parse = (date: string) => Date.parse(date.replace(' ', 'T') + 'Z');
    const seconds = Math.max(
        0,
        Math.floor(((end ? parse(end) : Date.now()) - parse(start)) / 1000),
    );
    return (
        Math.floor(seconds / 3600) +
        'h ' +
        Math.floor((seconds % 3600) / 60) +
        'm ' +
        (seconds % 60) +
        's'
    );
}
