<script setup lang="ts">
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import {
    computed,
    ref,
    watch,
    onMounted,
    onUnmounted,
    defineAsyncComponent,
} from 'vue';
import { Sun, Moon, Monitor as SystemIcon } from 'lucide-vue-next';
import { agentState, duration, availability as rate } from '@/lib/fleet';
import Operations, { type OperationsData } from '@/components/Operations.vue';
const LatencyChart = defineAsyncComponent(
    () => import('@/components/LatencyChart.vue'),
);
import {
    home,
    status,
    login,
    register,
    logout,
    invite,
    manage,
} from '@/routes';
import type { Row, Monitor, Check } from '@/types/monitoring';
import Skeleton from '@/components/ui/skeleton/Skeleton.vue';
import MonitorEditor from '@/components/MonitorEditor.vue';
import FleetSummary from '@/components/FleetSummary.vue';
import {
    PanelLeft,
    LayoutDashboard,
    Activity,
    Server,
    TriangleAlert,
    Bell,
    ChartColumn,
    ClipboardList,
    Wrench,
    Globe,
    Settings,
} from 'lucide-vue-next';
const icons: Record<string, typeof LayoutDashboard> = {
    Overview: LayoutDashboard,
    Monitors: Activity,
    Agents: Server,
    Incidents: TriangleAlert,
    Alerts: Bell,
    Reports: ChartColumn,
    Checks: ClipboardList,
    Maintenance: Wrench,
    'Status pages': Globe,
    Administration: Settings,
};
const color: Record<string, string> = {
    Operational: 'text-teal-600 dark:text-teal-400',
    Down: 'text-rose-600 dark:text-rose-400',
    Degraded: 'text-amber-600 dark:text-amber-400',
    Unknown: 'text-slate-500',
};
const editor = ref<InstanceType<typeof MonitorEditor>>();
const sidebar = ref(true);
const props = defineProps<{
    mode: string;
    auth?: { user?: { email: string } };
    summary?: {
        region: string;
        samples: number;
        healthy: number;
        latency: number;
    }[];
    openCount?: number;
    agentStats?: { agent_id: number; completed: number; failed: number }[];
    operations?: OperationsData;
    registration?: boolean;
    title?: string;
    socket?: { key: string; port: number };
    assignments?: { monitor_id: number; agent_id: number }[];
    history?: { monitor_id: number; healthy: number; total: number }[];
    windows?: {
        monitor_id: number;
        starts: string;
        ends: string;
        message: string;
    }[];
    events?: { monitor_id: number; opened: string; resolved: string }[];
    admin?: boolean;
    inviteToken?: string;
    monitors?: Monitor[];
    agents?: (Row & {
        seen: string;
        enabled: boolean;
        hostname: string;
        os: string;
        architecture: string;
        version: string;
        capabilities: string;
        workers: number;
        buffered: number;
        reconnects: number;
        offline: boolean;
        revoked: boolean;
    })[];
    alerts?: {
        id: number;
        channel: string;
        message: string;
        failure: string;
        attempts: number;
        sent: string;
        created_at: string;
    }[];
    reports?: {
        id: number;
        name: string;
        total: number;
        observed: number;
        average: number;
        p50: number;
        p95: number;
        p99: number;
        coverage: number;
        incidents: number;
        mttr: number;
        downtime: number;
        unknown: number;
        skipped: number;
        healthy: number;
    }[];
    checks?: Check[];
    incidents?: (Row & {
        opened: string;
        resolved: string;
        reason: string;
        acknowledged: string;
    })[];
}>();
const section = ref('Overview');
const theme = ref('system');
const themeOptions = ['system', 'light', 'dark'];
function applyTheme() {
    document.documentElement.classList.toggle(
        'dark',
        theme.value === 'dark' ||
            (theme.value === 'system' &&
                matchMedia('(prefers-color-scheme: dark)').matches),
    );
    localStorage.setItem('theme', theme.value);
}
watch(theme, applyTheme);
let disconnect: (() => void) | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;
onMounted(async () => {
    theme.value = localStorage.getItem('theme') ?? 'system';
    applyTheme();
    matchMedia('(prefers-color-scheme: dark)').addEventListener(
        'change',
        applyTheme,
    );
    if (props.socket) {
        const { listen } = await import('@/lib/live');
        disconnect = listen(props.socket, () => {
            if (!timer) {
                timer = setTimeout(() => {
                    timer = undefined;
                    router.reload({
                        only: [
                            'monitors',
                            'checks',
                            'incidents',
                            'alerts',
                            'agents',
                            'agentStats',
                            'summary',
                            'openCount',
                        ],
                    });
                }, 800);
            }
        });
    }
});
onUnmounted(() => {
    disconnect?.();
    clearTimeout(timer);
    matchMedia('(prefers-color-scheme: dark)').removeEventListener(
        'change',
        applyTheme,
    );
});
const search = ref(''),
    filter = ref(''),
    page = ref(1),
    selected = ref(0);
const filtered = computed(
    () =>
        props.monitors?.filter(
            (m) =>
                (!filter.value || m.state === filter.value) &&
                [m.name, m.target]
                    .join(' ')
                    .toLowerCase()
                    .includes(search.value.toLowerCase()),
        ) ?? [],
);
const visible = computed(() =>
    props.mode === 'public'
        ? props.monitors
        : filtered.value.slice((page.value - 1) * 15, page.value * 15),
);
watch([search, filter], () => {
    page.value = 1;
});
const range = ref({ from: '', until: '' });
const loadingReport = ref(false);
const reportError = ref('');
function report(days: number) {
    if (days) {
        range.value = {
            from: new Date(Date.now() - days * 86400000)
                .toISOString()
                .slice(0, 16),
            until: new Date(Date.now() + 60000).toISOString().slice(0, 16),
        };
    }
    if (range.value.from >= range.value.until) {
        reportError.value = 'Choose an end after the start.';
        return;
    }
    reportError.value = '';
    loadingReport.value = true;
    router.get(home().url, range.value, {
        onFinish: () => {
            loadingReport.value = false;
        },
        onError: () => {
            reportError.value = 'Could not load the requested period.';
        },
        only: ['reports'],
        preserveState: true,
        preserveScroll: true,
    });
}
watch(section, (value) => {
    if (value === 'Reports') {
        report(30);
    }
});
const chartData = computed(
    () =>
        props.checks
            ?.filter((c) => c.monitor_id === selected.value)
            .slice()
            .reverse() ?? [],
);
function details(id: number) {
    selected.value = id;
    section.value = 'Checks';
    router.get(
        home().url,
        { monitor: id },
        { only: ['checks'], preserveState: true },
    );
}
const credentials = useForm({ email: '', password: '' });
const agent = useForm({ name: '', region: '' });
function remove(id: number) {
    if (window.confirm('Archive monitor and stop all checks?')) {
        action('delete', id);
    }
}
function action(operation: string, id: number) {
    if (
        ['rotate', 'revoke'].includes(operation) &&
        !window.confirm('Invalidate the current credential?')
    ) {
        return;
    }
    router.post(manage([operation, id]).url, {}, { preserveScroll: true });
}
const recent = (id: number) =>
    props.checks
        ?.filter((c) => c.monitor_id === id)
        .slice(0, 30)
        .reverse() ?? [];
function availability(id: number) {
    const sample = recent(id);
    return sample.length
        ? ((100 * sample.filter((c) => c.ok).length) / sample.length).toFixed(
              1,
          ) + '%'
        : '—';
}
const active = (date: string) =>
    date && Date.parse(date.replace(' ', 'T') + 'Z') > Date.now();
if (props.mode !== 'login') {
    usePoll(15000, { except: ['inviteToken', 'reports'] });
}
</script>
<template>
    <div
        class="min-h-screen bg-slate-50 text-sm text-slate-900 dark:bg-slate-950 dark:text-slate-100"
    >
        <Head :title="mode === 'console' ? section : (title ?? 'Sign in')" />
        <header class="border-b border-slate-500/20">
            <div
                class="mx-auto flex max-w-7xl flex-wrap items-center gap-3 p-5"
            >
                <button
                    v-if="mode === 'console'"
                    aria-label="Toggle navigation"
                    :aria-expanded="sidebar"
                    @click="sidebar = !sidebar"
                >
                    <PanelLeft :size="17" />
                </button>
                <Link
                    :href="home()"
                    class="mr-auto flex items-center gap-2 text-xl font-bold tracking-tight"
                    ><svg
                        width="35"
                        height="35"
                        viewBox="0 0 36 36"
                        aria-hidden="true"
                    >
                        <rect width="36" height="36" rx="10" fill="#087e74" />
                        <path
                            d="M5 18h7l4-9 5 18 4-9h6"
                            fill="none"
                            stroke="white"
                            stroke-width="2.5"
                        /></svg
                    >Didban</Link
                >
                <button
                    type="button"
                    :aria-label="'Theme: ' + theme"
                    @click="
                        theme =
                            themeOptions[(themeOptions.indexOf(theme) + 1) % 3]
                    "
                >
                    <component
                        :is="
                            theme === 'dark'
                                ? Moon
                                : theme === 'light'
                                  ? Sun
                                  : SystemIcon
                        "
                        :size="16"
                    /></button
                ><Link :href="status()">Public status</Link>
                <details v-if="mode === 'console'" class="relative">
                    <summary class="cursor-pointer">Account</summary>
                    <article
                        class="absolute right-0 z-10 mt-2 space-y-3 shadow-lg"
                    >
                        <strong>{{ auth?.user?.email }}</strong
                        ><button
                            @click="
                                router.post(
                                    logout().url,
                                    {},
                                    { preserveState: false },
                                )
                            "
                        >
                            Sign out
                        </button>
                    </article>
                </details>
            </div>
        </header>
        <main
            class="mx-auto max-w-7xl p-5"
            :class="{
                'lg:grid lg:grid-cols-[12rem_minmax(0,1fr)] lg:gap-8':
                    mode === 'console' && sidebar,
            }"
        >
            <form
                v-if="mode === 'login'"
                class="mx-auto mt-20 max-w-sm"
                @submit.prevent="
                    credentials.post(login().url, { preserveState: false })
                "
            >
                <h1>Know before they notice.</h1>
                <label
                    >Email<input
                        v-model="credentials.email"
                        type="email"
                        autocomplete="username"
                        required /></label
                ><label
                    >Password<input
                        v-model="credentials.password"
                        type="password"
                        autocomplete="current-password"
                        required
                /></label>
                <p role="alert">
                    {{
                        credentials.errors.email || credentials.errors.password
                    }}
                </p>
                <button>Sign in</button
                ><button
                    v-if="registration"
                    type="button"
                    @click="
                        credentials.post(register().url, {
                            preserveState: false,
                        })
                    "
                >
                    Create viewer account
                </button>
            </form>
            <template v-else>
                <nav
                    v-if="mode === 'console' && sidebar"
                    class="mb-6 flex flex-wrap gap-2 lg:sticky lg:top-4 lg:flex-col lg:self-start lg:[&>button]:text-left"
                >
                    <button
                        v-for="tab in [
                            'Overview',
                            'Monitors',
                            'Agents',
                            'Incidents',
                            'Alerts',
                            'Reports',
                            'Checks',
                            ...(admin
                                ? [
                                      'Maintenance',
                                      'Status pages',
                                      'Administration',
                                  ]
                                : []),
                        ]"
                        class="flex items-center gap-3 !border-0 hover:bg-teal-600/10 aria-pressed:hover:bg-teal-700"
                        :key="tab"
                        :aria-pressed="section === tab"
                        @click="section = tab"
                    >
                        <component
                            :is="icons[tab]"
                            :size="17"
                            aria-hidden="true"
                        />{{ tab }}
                    </button>
                </nav>
                <section class="min-w-0">
                    <p
                        v-if="mode === 'console'"
                        class="mb-2 text-xs font-medium text-slate-500"
                    >
                        Workspace / {{ section }}
                    </p>
                    <h1>{{ mode === 'public' ? title : section }}</h1>
                    <Operations
                        v-if="
                            operations &&
                            [
                                'Maintenance',
                                'Status pages',
                                'Administration',
                                'Alerts',
                            ].includes(section)
                        "
                        :section="section"
                        :data="operations"
                        :monitors="monitors ?? []"
                    />
                    <section v-if="mode === 'public'" class="mb-6 space-y-3">
                        <p class="text-xl">
                            {{
                                !monitors?.length
                                    ? 'No services'
                                    : monitors.some((m) =>
                                            active(m.maintenance),
                                        )
                                      ? 'Maintenance in progress'
                                      : monitors.every(
                                              (m) => m.state === 'Operational',
                                          )
                                        ? 'All services operational'
                                        : 'Service updates'
                            }}
                        </p>
                        <p v-for="w in windows" :key="w.monitor_id + w.starts">
                            {{ w.message }} · {{ w.starts }} – {{ w.ends }} UTC
                        </p>
                        <p v-for="e in events" :key="e.monitor_id + e.opened">
                            {{
                                monitors?.find((m) => m.id === e.monitor_id)
                                    ?.name
                            }}
                            · {{ e.opened }} UTC ·
                            {{
                                e.resolved
                                    ? 'Recovered ' + e.resolved
                                    : 'Ongoing'
                            }}
                        </p>
                    </section>
                    <div
                        v-if="mode === 'console' && section === 'Overview'"
                        class="mb-7 grid grid-cols-2 gap-3 md:grid-cols-4"
                    >
                        <article
                            v-for="state in [
                                'Operational',
                                'Degraded',
                                'Down',
                                'Unknown',
                            ]"
                            :key="state"
                        >
                            <span class="flex items-center gap-2"
                                ><i
                                    class="h-2 w-2 rounded-full bg-current"
                                    :class="color[state]"
                                />{{ state }}</span
                            ><strong class="mt-2 block text-3xl">{{
                                monitors?.filter(
                                    (m) => m.enabled && m.state === state,
                                ).length
                            }}</strong>
                        </article>
                    </div>
                    <FleetSummary
                        v-if="mode === 'console' && section === 'Overview'"
                        :monitors="monitors ?? []"
                        :agents="agents ?? []"
                        :regions="summary ?? []"
                        :incidents="incidents ?? []"
                        :open-count="openCount ?? 0"
                        :checks="checks ?? []"
                    />
                    <template
                        v-if="section === 'Overview' || section === 'Monitors'"
                    >
                        <MonitorEditor
                            ref="editor"
                            v-if="admin && section === 'Monitors'"
                            :agents="agents"
                            :assignments="assignments"
                        />
                        <div
                            v-if="mode === 'console'"
                            class="mb-4 flex flex-wrap items-center gap-3"
                        >
                            <label
                                >Search<input
                                    v-model="search"
                                    type="search"
                                    placeholder="Name or target" /></label
                            ><label
                                >State<select v-model="filter">
                                    <option value="">All</option>
                                    <option
                                        v-for="state in [
                                            'Operational',
                                            'Degraded',
                                            'Down',
                                            'Unknown',
                                        ]"
                                        :key="state"
                                    >
                                        {{ state }}
                                    </option>
                                </select></label
                            ><button :disabled="page === 1" @click="page--">
                                Previous</button
                            >{{ page }} /
                            {{ Math.max(1, Math.ceil(filtered.length / 15))
                            }}<button
                                :disabled="page * 15 >= filtered.length"
                                @click="page++"
                            >
                                Next
                            </button>
                        </div>
                        <p v-if="!monitors?.length">No services to display.</p>
                        <p
                            v-else-if="mode === 'console'"
                            class="mb-3 opacity-70"
                        >
                            Pass rate across agents · up to 30 checks per
                            service from the latest 100 checks
                        </p>
                        <article
                            v-for="m in visible"
                            :key="m.id"
                            class="mb-2 flex flex-wrap items-center gap-4"
                        >
                            <div class="mr-auto">
                                <strong>{{ m.name }}</strong>
                                <div class="break-all opacity-65">
                                    {{ m.target }}
                                </div>
                            </div>
                            <template v-if="mode === 'console'"
                                ><div class="flex gap-0.5">
                                    <i
                                        v-for="c in recent(m.id)"
                                        :key="c.id"
                                        :title="c.checked + ' ' + c.detail"
                                        class="h-6 w-1.5 rounded-sm"
                                        :class="
                                            c.ok ? 'bg-teal-500' : 'bg-rose-500'
                                        "
                                    />
                                </div>
                                {{ availability(m.id) }}</template
                            >
                            <b :class="color[m.state]">{{
                                active(m.maintenance)
                                    ? 'Maintenance'
                                    : mode === 'console' && !m.enabled
                                      ? 'Paused'
                                      : m.state
                            }}</b>
                            <template v-if="mode === 'public'"
                                ><span
                                    v-for="h in history?.filter(
                                        (row) => row.monitor_id === m.id,
                                    )"
                                    :key="h.monitor_id"
                                    >{{ rate(h.healthy, h.total) }} · 30d</span
                                ></template
                            >
                            <button
                                v-if="mode === 'console'"
                                @click="details(m.id)"
                            >
                                History
                            </button>
                            <template v-if="admin && section === 'Monitors'"
                                ><button @click="editor?.edit(m)">Edit</button
                                ><button @click="remove(m.id)">
                                    Archive
                                </button></template
                            >
                            <template v-if="admin && section === 'Monitors'"
                                ><button
                                    @click="
                                        action(
                                            m.enabled && !active(m.maintenance)
                                                ? 'pause'
                                                : 'resume',
                                            m.id,
                                        )
                                    "
                                >
                                    {{
                                        m.enabled && !active(m.maintenance)
                                            ? 'Pause'
                                            : 'Resume'
                                    }}</button
                                ><button @click="action('maintain', m.id)">
                                    Maintain 1h
                                </button></template
                            >
                        </article>
                    </template>
                    <template v-if="section === 'Agents'">
                        <form
                            v-if="admin"
                            class="mb-4 grid items-end gap-3 sm:grid-cols-3"
                            @submit.prevent="
                                agent.post(invite().url, {
                                    onSuccess: () => agent.reset(),
                                })
                            "
                        >
                            <label
                                >Name<input
                                    v-model="agent.name"
                                    required /></label
                            ><label
                                >Region<input
                                    v-model="agent.region"
                                    required /></label
                            ><button>Issue invitation</button>
                            <p>{{ Object.values(agent.errors).join(' ') }}</p>
                        </form>
                        <details v-if="admin" class="mb-4">
                            <summary>Enrollment instructions</summary>
                            <p>
                                Set DIDBAN_SERVER to your HTTPS control plane.
                                Read the invitation privately in Bash, then
                                store the permanent credential on the agent.
                            </p>
                            <pre class="overflow-auto p-3">
read -rs invitation
DIDBAN_AGENT_TOKEN="$invitation" didban-agent enroll --token-file agent.token
unset invitation
didban-agent run --token-file agent.token</pre>
                        </details>
                        <p v-if="inviteToken" class="mb-5 break-all">
                            One-time token · expires in 15 minutes
                            <code>{{ inviteToken }}</code>
                        </p>
                        <article
                            v-for="a in agents"
                            :key="a.id"
                            class="mb-2 flex flex-wrap items-center gap-4"
                        >
                            <b>{{ a.name }}</b>{{ a.region }} ·
                            {{ agentState(a)
                            }}<small
                                >{{ a.hostname }} {{ a.os }}
                                {{ a.architecture }} {{ a.version }}
                                {{ a.capabilities }} · {{ a.workers }} workers ·
                                {{ a.buffered }} pending ·
                                {{ a.reconnects }} reconnects</small
                            ><template v-if="admin && !a.revoked"
                                ><button
                                    @click="
                                        action(
                                            a.enabled ? 'disable' : 'enable',
                                            a.id,
                                        )
                                    "
                                >
                                    {{
                                        a.enabled ? 'Disable' : 'Enable'
                                    }}</button
                                ><button @click="action('rotate', a.id)">
                                    Rotate token
                                </button></template
                            >
                            <small
                                v-for="stat in agentStats?.filter(
                                    (row) => row.agent_id === a.id,
                                )"
                                :key="stat.agent_id"
                                >24h · {{ stat.completed }} completed ·
                                {{ stat.failed }} failed</small
                            >
                            {{
                                a.revoked
                                    ? 'Revoked'
                                    : a.seen
                                      ? 'Last seen ' + a.seen + ' UTC'
                                      : 'Pending'
                            }}<button
                                v-if="admin && !a.revoked"
                                class="ml-auto"
                                @click="action('revoke', a.id)"
                            >
                                Revoke
                            </button>
                        </article></template
                    >
                    <template v-if="section === 'Incidents'"
                        ><p v-if="!incidents?.length">No incidents recorded.</p>
                        <article
                            v-for="i in incidents"
                            :key="i.id"
                            class="mb-2"
                        >
                            <b>{{ i.name }}</b> · {{ i.opened }} UTC ·
                            {{
                                i.resolved
                                    ? 'Resolved ' + i.resolved
                                    : i.acknowledged
                                      ? 'Acknowledged'
                                      : 'Open'
                            }}
                            <p>
                                {{ i.reason }} ·
                                {{ duration(i.opened, i.resolved) }}
                            </p>
                            <p v-if="i.acknowledged">
                                Acknowledged {{ i.acknowledged }} UTC
                            </p>
                            <button
                                v-if="admin && !i.resolved && !i.acknowledged"
                                @click="action('ack', i.id)"
                            >
                                Acknowledge
                            </button>
                        </article></template
                    >
                    <template v-if="section === 'Alerts'">
                        <p v-if="!alerts?.length">No deliveries recorded.</p>
                        <article v-for="a in alerts" :key="a.id" class="mb-2">
                            <strong>{{ a.message }}</strong> · {{ a.channel }} ·
                            {{ a.created_at }} UTC ·
                            {{
                                a.sent
                                    ? 'Sent'
                                    : a.attempts >= 5
                                      ? 'Failed'
                                      : 'Pending'
                            }}
                            · {{ a.attempts }} attempts {{ a.failure }}
                        </article></template
                    >
                    <template v-if="section === 'Reports'"
                        ><form
                            class="mb-3 flex flex-wrap items-center gap-3"
                            @submit.prevent="report(0)"
                        >
                            <button
                                v-for="d in [1, 7, 30]"
                                :key="d"
                                type="button"
                                @click="report(d)"
                            >
                                {{ d }}d</button
                            ><label
                                >From UTC<input
                                    v-model="range.from"
                                    required
                                    type="datetime-local" /></label
                            ><label
                                >Until UTC<input
                                    v-model="range.until"
                                    required
                                    type="datetime-local" /></label
                            ><button>Apply</button>
                        </form>
                        <p class="mb-4">
                            Operational rounds divided by observed rounds.
                            Degraded rounds count against availability. Unknown
                            and skipped rounds are excluded.
                        </p>
                        <p v-if="reportError" role="alert">{{ reportError }}</p>
                        <div
                            v-if="loadingReport"
                            aria-label="Loading reports"
                            role="status"
                        >
                            <Skeleton
                                v-for="n in 3"
                                :key="n"
                                class="mb-3 h-24"
                            />
                        </div>
                        <p v-else-if="!reports?.length">
                            No services in this period.
                        </p>
                        <article
                            v-for="r in loadingReport ? [] : reports"
                            :key="r.id"
                            class="mb-2"
                        >
                            <strong>{{ r.name }}</strong> ·
                            {{
                                Number(r.observed)
                                    ? ((100 * r.healthy) / r.observed).toFixed(
                                          2,
                                      ) + '%'
                                    : 'No data'
                            }}
                            · {{ r.observed }} of {{ r.total }} rounds observed
                            <p>
                                Coverage {{ r.coverage ?? '—' }}% · Unknown
                                {{ r.unknown }} · Skipped {{ r.skipped }}
                            </p>
                            <p>
                                Average {{ r.average ?? '—' }} ms · P50
                                {{ r.p50 ?? '—' }} · P95 {{ r.p95 ?? '—' }} ·
                                P99
                                {{ r.p99 ?? '—' }}
                            </p>
                            <p>
                                {{ r.incidents }} incidents · {{ r.downtime }} s
                                downtime · MTTR {{ r.mttr ?? '—' }} s
                            </p>
                        </article></template
                    >
                    <template v-if="section === 'Checks'"
                        ><label
                            >Service<select
                                :value="selected"
                                @change="
                                    details(
                                        Number(
                                            ($event.target as HTMLSelectElement)
                                                .value,
                                        ),
                                    )
                                "
                            >
                                <option value="0">All</option>
                                <option
                                    v-for="m in monitors"
                                    :key="m.id"
                                    :value="m.id"
                                >
                                    {{ m.name }}
                                </option>
                            </select></label
                        ><LatencyChart v-if="selected" :points="chartData" />
                        <p v-if="!checks?.length">Waiting for results.</p>
                        <article
                            v-for="c in checks"
                            :key="c.id"
                            class="mb-1 flex flex-wrap gap-4"
                        >
                            <b class="mr-auto">{{ c.name }}</b>{{ c.agent }}
                            {{ c.region }} · {{ c.checked }} UTC · {{ c.ms }} ms
                            · {{ c.detail }} {{ c.certificate_expiry }}
                        </article></template
                    >
                </section></template
            >
        </main>
    </div>
</template>
<style scoped>
@reference "../../css/app.css";
article,
form {
    @apply rounded-xl border border-slate-500/20 bg-white p-5 dark:bg-slate-900;
}
input:not([type='checkbox']),
select {
    @apply my-2 block w-full rounded-md border border-slate-500/40 bg-transparent p-2;
}
button {
    @apply cursor-pointer rounded-lg border border-slate-500/25 px-4 py-2 font-medium hover:border-teal-500;
}
form button,
button[aria-pressed='true'] {
    @apply bg-teal-700 text-white;
}
h1 {
    @apply mb-6 text-2xl font-semibold tracking-tight;
}
</style>
