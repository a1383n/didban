<script setup lang="ts">
import { computed, defineAsyncComponent } from 'vue';
import { agentState, availability } from '@/lib/fleet';
import type { Monitor, Check } from '@/types/monitoring';
const LatencyChart = defineAsyncComponent(() => import('./LatencyChart.vue'));
const props = defineProps<{
    monitors: Monitor[];
    agents: {
        enabled: boolean;
        revoked: boolean;
        seen: string;
        offline: boolean;
    }[];
    regions: {
        region: string;
        samples: number;
        healthy: number;
        latency: number;
    }[];
    incidents: { name: string; id: number; opened: string; resolved: string }[];
    checks: Check[];
    openCount: number;
}>();
const total = computed(() =>
    props.regions.reduce((sum, row) => sum + Number(row.samples), 0),
);
const healthy = computed(() =>
    props.regions.reduce((sum, row) => sum + Number(row.healthy), 0),
);
const average = computed(() =>
    total.value
        ? Math.round(
              props.regions.reduce(
                  (sum, row) => sum + row.latency * row.samples,
                  0,
              ) / total.value,
          ) + ' ms'
        : 'No data',
);
</script>
<template>
    <section class="mb-8 space-y-4">
        <div class="flex flex-wrap gap-4 text-slate-600 dark:text-slate-300">
            <span
                >{{ monitors.length }} services ·
                {{ monitors.filter((m) => !m.enabled).length }} paused</span
            >
            <span
                >{{ agents.filter((a) => agentState(a) === 'Online').length }}
                agents online ·
                {{ agents.filter((a) => agentState(a) === 'Offline').length }}
                offline</span
            >
            <span>{{ openCount }} open incidents</span>
        </div>
        <div class="grid gap-4 lg:grid-cols-2">
            <article class="rounded-xl border border-slate-500/20 p-5">
                <h2 class="mb-4 font-semibold">
                    Regional checks · last 24 hours
                </h2>
                <p v-if="!total">Waiting for the first check.</p>
                <p v-else>
                    {{ total }} results ·
                    {{ availability(healthy, total) }} passed ·
                    {{ average }} average
                </p>
                <div v-for="r in regions" :key="r.region" class="mt-4">
                    <p class="flex justify-between">
                        <span>{{ r.region }}</span
                        ><span
                            >{{ availability(r.healthy, r.samples) }} ·
                            {{ Math.round(r.latency) }} ms</span
                        >
                    </p>
                    <progress
                        class="w-full accent-teal-600"
                        :aria-label="r.region"
                        :value="Number(r.healthy)"
                        :max="Number(r.samples)"
                    />
                </div>
            </article>
            <article class="rounded-xl border border-slate-500/20 p-5">
                <h2 class="mb-4 font-semibold">Recent incidents</h2>
                <p v-if="!incidents.length">No incidents recorded.</p>
                <p
                    v-for="event in incidents.slice(0, 4)"
                    :key="event.id"
                    class="mb-2"
                >
                    {{ event.name }} ·
                    {{ event.resolved ? 'Resolved' : 'Open' }} ·
                    {{ event.resolved || event.opened }} UTC
                </p>
            </article>
        </div>
        <LatencyChart
            v-if="checks.length > 1"
            :points="checks.slice().reverse()"
        />
    </section>
</template>
