// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { agentState, availability, duration } from '../resources/js/lib/fleet';
import Console from '../resources/js/pages/Console.vue';
import { router } from '@inertiajs/vue3';
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    Head: { template: '<span/>' },
    Link: { template: '<a><slot/></a>' },
    usePoll: vi.fn(),
}));
beforeEach(() => {
    vi.stubGlobal('scrollTo', vi.fn());
    vi.stubGlobal('matchMedia', () => ({
        matches: false,
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
    }));
});
const render = (props: Record<string, unknown>) =>
    mount(Console, {
        props: { mode: 'console', ...props },
        global: { stubs: { Head: true, Link: true, LatencyChart: true } },
    });
it('uses a distinct no-data state', () => {
    expect(availability(0, 0)).toBe('No data');
    expect(availability(99, 100)).toBe('99.00%');
});
it('distinguishes stale from revoked agents', () => {
    const agent = {
        seen: '2026-01-01 00:00:00',
        enabled: true,
        offline: false,
        revoked: false,
    };
    expect(agentState(agent, Date.parse('2026-01-01T00:01:05Z'))).toBe('Stale');
    expect(agentState({ ...agent, revoked: true })).toBe('Revoked');
    expect(duration(agent.seen, '2026-01-01 01:02:03')).toBe('1h 2m 3s');
});
it('keeps the viewer read-only', async () => {
    const wrapper = render({ admin: false, monitors: [] });
    expect(wrapper.text()).not.toContain('Administration');
    await wrapper.findAll('nav button')[1].trigger('click');
    expect(wrapper.text()).not.toContain('Add monitor');
    wrapper.unmount();
});
it('offers public status without management controls', () => {
    const wrapper = render({
        mode: 'public',
        title: 'Infrastructure',
        monitors: [{ id: 1, name: 'Billing', state: 'Operational' }],
    });
    expect(wrapper.text()).toContain('All services operational');
    expect(wrapper.text()).toContain('Billing');
    expect(wrapper.find('nav').exists()).toBe(false);
    wrapper.unmount();
});
it('filters and edits monitors and validates encrypted options locally', async () => {
    const wrapper = render({
        admin: true,
        monitors: [
            {
                id: 1,
                name: 'Billing',
                state: 'Operational',
                kind: 'http',
                target: 'https://example.test',
            },
        ],
    });
    await wrapper.findAll('nav button')[1].trigger('click');
    const search = wrapper.get('input[type=search]');
    await search.setValue('unrelated');
    expect(wrapper.text()).not.toContain('Billing');
    await search.setValue('');
    await wrapper
        .findAll('button')
        .find((button) => button.text() === 'Edit')!
        .trigger('click');
    expect(wrapper.text()).toContain('Save changes');
    await wrapper.get('details input').setValue('{');
    await wrapper.get('form').trigger('submit');
    expect(wrapper.text()).toContain('Invalid options JSON');
    wrapper.unmount();
});
it('requests the report separately', async () => {
    const visit = vi.spyOn(router, 'get').mockImplementation(() => {});
    const wrapper = render({});
    await wrapper
        .findAll('nav button')
        .find((button) => button.text() === 'Reports')!
        .trigger('click');
    expect(visit).toHaveBeenCalledOnce();
    wrapper.unmount();
    visit.mockRestore();
});
it('displays the report loading state before a response arrives', async () => {
    const visit = vi.spyOn(router, 'get').mockImplementation(() => {});
    const wrapper = render({});
    await wrapper
        .findAll('nav button')
        .find((button) => button.text() === 'Reports')!
        .trigger('click');
    expect(wrapper.find('[aria-label="Loading reports"]').exists()).toBe(true);
    visit.mockRestore();
    wrapper.unmount();
});
it('shows enrollment instructions and acknowledged incidents', async () => {
    const wrapper = render({
        admin: true,
        incidents: [
            {
                id: 3,
                name: 'API',
                reason: 'timeout',
                opened: '2026-01-01 01:00:00',
                acknowledged: '2026-01-01 01:02:00',
            },
        ],
    });
    await wrapper
        .findAll('nav button')
        .find((b) => b.text() === 'Agents')!
        .trigger('click');
    expect(wrapper.text()).toContain('didban-agent enroll');
    await wrapper
        .findAll('nav button')
        .find((b) => b.text() === 'Incidents')!
        .trigger('click');
    expect(wrapper.text()).toContain('Acknowledged');
    expect(wrapper.text()).toContain('timeout');
    wrapper.unmount();
});
it('renders DNS fields in place of HTTP and TLS options', async () => {
    const wrapper = render({ admin: true });
    await wrapper
        .findAll('nav button')
        .find((b) => b.text() === 'Monitors')!
        .trigger('click');
    await wrapper.get('form select').setValue('dns');
    expect(wrapper.text()).toContain('CNAME');
    expect(wrapper.text()).not.toContain('Expected status');
    await wrapper.get('form select').setValue('tls');
    expect(wrapper.text()).toContain('Warning threshold');
    wrapper.unmount();
});
