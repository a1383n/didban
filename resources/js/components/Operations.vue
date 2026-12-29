<script setup lang="ts">
import { router, useForm, Link } from '@inertiajs/vue3';
import {
    saveAccount,
    saveChannel,
    saveWindow,
    savePage,
    saveSettings,
    operate,
    publicPage,
} from '@/routes';
type Channel = {
    id: number;
    name: string;
    kind: string;
    enabled: boolean;
    cooldown: number;
};
export type OperationsData = {
    users: { id: number; email: string; admin: boolean }[];
    settings: {
        retention?: string;
        registration?: string;
        login_limit?: string;
    };
    channels: Channel[];
    assignments: { channel_id: number; monitor_id: number }[];
    pages: { id: number; name: string; slug: string }[];
    windows: {
        id: number;
        monitor_id: number;
        starts: string;
        ends: string;
        message: string;
    }[];
    audits: {
        id: number;
        action: string;
        user_id: number;
        resource: string;
        created_at: string;
    }[];
};
const props = defineProps<{
    data: OperationsData;
    monitors: { name: string; id: number }[];
    section: string;
}>();
const channel = useForm({
    id: null as number | null,
    name: '',
    kind: 'mail',
    credential: '',
    chat: '',
    enabled: true,
    cooldown: 0,
    monitors: [] as number[],
});
const schedule = useForm({
    message: '',
    starts: '',
    ends: '',
    monitors: [] as number[],
});
const page = useForm({ name: '', slug: '', monitors: [] as number[] });
const user = useForm({ email: '', password: '', admin: false });
const settings = useForm({
    retention: Number(props.data.settings.retention ?? 90),
    registration: Boolean(Number(props.data.settings.registration)),
    login_limit: Number(props.data.settings.login_limit ?? 5),
});
function change(operation: string, id: number) {
    if (
        operation.startsWith('remove') &&
        !window.confirm('Remove this item?')
    ) {
        return;
    }
    router.post(operate([operation, id]).url, {}, { preserveScroll: true });
}
function edit(row: Channel) {
    channel.reset();
    Object.assign(channel, {
        ...row,
        enabled: Boolean(row.enabled),
        monitors: props.data.assignments
            .filter((a) => a.channel_id === row.id)
            .map((a) => a.monitor_id),
    });
}
</script>
<template>
    <section class="space-y-3">
        <template v-if="section === 'Alerts'">
            <form
                @submit.prevent="
                    channel.post(saveChannel().url, {
                        onSuccess: () => channel.reset(),
                    })
                "
            >
                <label
                    >Channel name<input v-model="channel.name" required
                /></label>
                <label
                    >Transport<select v-model="channel.kind">
                        <option>mail</option>
                        <option>webhook</option>
                        <option>telegram</option>
                    </select></label
                >
                <label
                    >{{
                        channel.kind === 'mail'
                            ? 'Recipient email'
                            : channel.kind === 'telegram'
                              ? 'Bot token'
                              : 'HTTPS destination'
                    }}<input
                        v-model="channel.credential"
                        type="password"
                        autocomplete="new-password"
                        :placeholder="
                            channel.id ? 'Leave empty to keep credentials' : ''
                        "
                        :required="!channel.id"
                /></label>
                <label v-if="channel.kind === 'telegram'"
                    >Chat ID<input v-model="channel.chat"
                /></label>
                <label
                    >Cooldown in seconds<input
                        v-model.number="channel.cooldown"
                        type="number"
                        min="0"
                /></label>
                <label
                    >Monitors (empty means all)<select
                        v-model="channel.monitors"
                        multiple
                    >
                        <option v-for="m in monitors" :key="m.id" :value="m.id">
                            {{ m.name }}
                        </option>
                    </select></label
                >
                <label
                    ><input v-model="channel.enabled" type="checkbox" />
                    Enabled</label
                >
                <button>Save channel</button
                ><button
                    v-if="channel.id"
                    type="button"
                    @click="channel.reset()"
                >
                    Cancel
                </button>
                <p role="alert">
                    {{ Object.values(channel.errors).join(' ') }}
                </p>
            </form>
            <article v-for="c in data.channels" :key="c.id">
                <strong>{{ c.name }}</strong> {{ c.kind }} · {{ c.cooldown }}s
                <button @click="edit(c)">Edit</button
                ><button v-if="c.enabled" @click="change('test-channel', c.id)">
                    Test</button
                ><button @click="change('remove-channel', c.id)">Remove</button>
            </article>
            <h2>Delivery history</h2>
        </template>
        <template v-if="section === 'Maintenance'">
            <form
                @submit.prevent="
                    schedule.post(saveWindow().url, {
                        onSuccess: () => schedule.reset(),
                    })
                "
            >
                <label
                    >Public announcement<input
                        v-model="schedule.message"
                        required
                /></label>
                <label
                    >Start (UTC)<input
                        v-model="schedule.starts"
                        type="datetime-local"
                        required /></label
                ><label
                    >End (UTC)<input
                        v-model="schedule.ends"
                        type="datetime-local"
                        required
                /></label>
                <label
                    >Monitors<select
                        v-model="schedule.monitors"
                        multiple
                        required
                    >
                        <option v-for="m in monitors" :key="m.id" :value="m.id">
                            {{ m.name }}
                        </option>
                    </select></label
                ><button>Schedule maintenance</button>
                <p role="alert">
                    {{ Object.values(schedule.errors).join(' ') }}
                </p>
            </form>
            <article v-for="w in data.windows" :key="w.id">
                <b>{{ monitors.find((m) => m.id === w.monitor_id)?.name }}</b> ·
                {{ w.message }} · {{ w.starts }} – {{ w.ends }} UTC
                <button
                    v-if="
                        Date.parse(w.ends.replace(' ', 'T') + 'Z') > Date.now()
                    "
                    @click="change('cancel-window', w.id)"
                >
                    Cancel
                </button>
            </article>
        </template>
        <template v-if="section === 'Status pages'">
            <form
                @submit.prevent="
                    page.post(savePage().url, { onSuccess: () => page.reset() })
                "
            >
                <label>Page name<input v-model="page.name" required /></label
                ><label>URL slug<input v-model="page.slug" required /></label
                ><label
                    >Publish these services<select
                        v-model="page.monitors"
                        multiple
                        required
                    >
                        <option v-for="m in monitors" :key="m.id" :value="m.id">
                            {{ m.name }}
                        </option>
                    </select></label
                >
                <button>Publish</button>
                <p role="alert">{{ Object.values(page.errors).join(' ') }}</p>
            </form>
            <article v-for="p in data.pages" :key="p.id">
                <Link :href="publicPage(p.slug)"
                    >{{ p.name }} · {{ publicPage(p.slug).url }}</Link
                ><button @click="change('remove-page', p.id)">Remove</button>
            </article>
        </template>
        <template v-if="section === 'Administration'">
            <form @submit.prevent="settings.post(saveSettings().url)">
                <label
                    >Retention in days<input
                        v-model.number="settings.retention"
                        type="number"
                        min="7"
                        max="3650" /></label
                ><label
                    >Login attempts per minute<input
                        v-model.number="settings.login_limit"
                        type="number"
                        min="3"
                        max="20" /></label
                ><label
                    ><input v-model="settings.registration" type="checkbox" />
                    Allow public viewer signup</label
                ><button>Save settings</button>
                <p role="alert">
                    {{ Object.values(settings.errors).join(' ') }}
                </p>
            </form>
            <form
                @submit.prevent="
                    user.post(saveAccount().url, {
                        onSuccess: () => user.reset(),
                    })
                "
            >
                <label
                    >Email<input
                        v-model="user.email"
                        type="email"
                        required /></label
                ><label
                    >Password<input
                        v-model="user.password"
                        type="password"
                        autocomplete="new-password"
                        minlength="12"
                        required /></label
                ><label
                    ><input v-model="user.admin" type="checkbox" />
                    Administrator</label
                ><button>Add user</button>
                <p role="alert">{{ Object.values(user.errors).join(' ') }}</p>
            </form>
            <article v-for="u in data.users" :key="u.id">
                <strong>{{ u.email }}</strong>
                {{ u.admin ? 'Administrator' : 'Viewer' }}
                <button @click="change(u.admin ? 'demote' : 'promote', u.id)">
                    Change role</button
                ><button @click="change('remove-user', u.id)">Remove</button>
            </article>
            <h2>Audit log</h2>
            <article v-for="a in data.audits" :key="a.id">
                {{ a.created_at }} UTC · User {{ a.user_id }} · {{ a.action }}
                {{ a.resource }}
            </article>
        </template>
    </section>
</template>
<style scoped>
@reference "../../css/app.css";
form,
article {
    @apply mb-4 flex flex-wrap items-center gap-4 rounded-xl border border-slate-400/30 bg-white p-4 dark:bg-slate-900;
}
input:not([type='checkbox']),
select {
    @apply mt-1 block max-w-full rounded-lg border border-slate-400/50 bg-transparent p-2;
}
button {
    @apply cursor-pointer rounded-lg border border-slate-400/40 px-3 py-2 hover:border-teal-500;
}
form button {
    @apply bg-teal-700 text-white;
}
h2 {
    @apply text-xl font-semibold;
}
</style>
