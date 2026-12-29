<script setup lang="ts">
import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { createMonitor } from '@/routes';
import type { Monitor, Row } from '@/types/monitoring';
const props = defineProps<{
    agents?: (Row & { revoked: boolean })[];
    assignments?: { monitor_id: number; agent_id: number }[];
}>();
const advanced = ref('');
const monitor = useForm({
    id: null as number | null,
    description: '',
    agents: [] as number[],
    redirects: true,
    clear_options: false,
    name: '',
    target: '',
    kind: 'http',
    policy: 'majority',
    period: 30,
    timeout: 5,
    failures: 2,
    recoveries: 2,
    public: false,
    region: '',
    method: 'GET',
    keyword: '',
    expected: '',
    warning: 7,
    record: 'ADDRESS',
});
function edit(m: Monitor) {
    monitor.clearErrors();
    advanced.value = '';
    Object.assign(monitor, {
        id: m.id,
        name: m.name,
        target: m.target,
        description: m.description ?? '',
        policy: m.policy,
        kind: m.kind,
        period: m.period,
        timeout: m.timeout,
        failures: m.failures,
        recoveries: m.recoveries,
        public: Boolean(m.public),
        region: m.region ?? '',
        method: m.method,
        keyword: m.keyword ?? '',
        expected: m.expected ?? '',
        record: m.record,
        warning: m.warning,
        redirects: Boolean(m.redirects),
        clear_options: false,
        agents:
            props.assignments
                ?.filter((a) => a.monitor_id === m.id)
                .map((a) => a.agent_id) ?? [],
    });
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
function save() {
    let options: unknown = null;
    try {
        options = advanced.value ? JSON.parse(advanced.value) : null;
    } catch {
        monitor.setError('target', 'Invalid options JSON');
        return;
    }
    monitor
        .transform((data) => ({
            ...data,
            options,
            keyword: data.method === 'HEAD' ? '' : data.keyword,
        }))
        .post(createMonitor().url, {
            onSuccess: () => {
                monitor.reset();
                advanced.value = '';
            },
        });
}
const intervals = ['period', 'timeout', 'failures', 'recoveries'] as const;

defineExpose({ edit });
</script>
<template>
    <form class="mb-6 grid gap-3 sm:grid-cols-3" @submit.prevent="save">
        <label>Name<input v-model="monitor.name" required /></label
        ><label
            >Protocol<select v-model="monitor.kind">
                <option
                    v-for="kind in ['http', 'tcp', 'tls', 'dns', 'icmp']"
                    :key="kind"
                >
                    {{ kind }}
                </option>
            </select></label
        >
        <label
            >Target<input
                v-model="monitor.target"
                required
                placeholder="URL, host or host:port"
        /></label>
        <label
            >Region<select v-model="monitor.region">
                <option value="">All regions</option>
                <option
                    v-for="region in new Set(
                        agents?.filter((a) => !a.revoked).map((a) => a.region),
                    )"
                    :key="region"
                >
                    {{ region }}
                </option>
            </select></label
        >
        <template v-if="monitor.kind === 'http'">
            <label
                >Method<select v-model="monitor.method">
                    <option>GET</option>
                    <option>HEAD</option>
                    <option>POST</option>
                </select></label
            >
            <label
                >Expected status<input
                    v-model="monitor.expected"
                    type="number"
                    min="100"
                    max="599"
                    placeholder="Any 2xx"
            /></label>
            <label v-if="monitor.method === 'GET'"
                >Response contains<input
                    v-model="monitor.keyword"
                    maxlength="128"
            /></label>
        </template>
        <label v-if="monitor.kind === 'tls'"
            >Warning threshold (days)<input
                v-model.number="monitor.warning"
                type="number"
                min="1"
                max="365"
        /></label>
        <label v-if="monitor.kind === 'dns'"
            >Record<select v-model="monitor.record">
                <option
                    v-for="kind in [
                        'ADDRESS',
                        'A',
                        'AAAA',
                        'CNAME',
                        'TXT',
                        'MX',
                    ]"
                    :key="kind"
                >
                    {{ kind }}
                </option>
            </select></label
        >
        <label v-for="field in intervals" :key="field" class="capitalize"
            >{{ field }}
            {{ field === 'period' || field === 'timeout' ? '(s)' : ''
            }}<input
                v-model.number="monitor[field]"
                type="number"
                min="1"
                required
        /></label>
        <label
            >Failure policy<select v-model="monitor.policy">
                <option>majority</option>
                <option>any</option>
                <option>all</option>
            </select></label
        >
        <label
            ><input v-model="monitor.public" type="checkbox" /> Publish
            status</label
        ><label>Description<input v-model="monitor.description" /></label
        ><label
            >Assigned agents (empty means all in region)<select
                v-model="monitor.agents"
                multiple
            >
                <option v-for="a in agents" :key="a.id" :value="a.id">
                    {{ a.name }} · {{ a.region }}
                </option>
            </select></label
        >
        <label v-if="monitor.kind === 'http'"
            ><input v-model="monitor.redirects" type="checkbox" /> Follow
            redirects</label
        >
        <details
            v-if="['http', 'dns'].includes(monitor.kind)"
            class="sm:col-span-3"
        >
            <summary>Encrypted options</summary>
            <label
                >JSON · headers and body for HTTP, resolver and answer for
                DNS<input
                    v-model="advanced"
                    placeholder="Leave blank to preserve existing values" /></label
            ><label
                ><input v-model="monitor.clear_options" type="checkbox" /> Clear
                stored options</label
            >
        </details>
        <button>
            {{ monitor.id ? 'Save changes' : 'Add monitor' }}</button
        ><button
            v-if="monitor.id"
            type="button"
            @click="
                monitor.reset();
                advanced = '';
            "
        >
            Cancel
        </button>
        <p role="alert">
            {{ Object.values(monitor.errors).join(' ') }}
        </p>
    </form>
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
