<script setup>
// Connected ShipStation accounts: health, settings, syncs, pushing an order,
// and connecting a new account.
import { reactive, ref } from 'vue';
import { t } from '../i18n.js';
import { action, ago, post, stateVariant, when } from '../lib/shared.js';
import ShipStationNav from '../components/ShipStationNav.vue';
import ConnectionForm from '../components/ConnectionForm.vue';

const {
    layouts: { AppLayout },
    Inertia: { Head, Link },
    ui: { PageHeader, Card, StatTile, Badge, Button },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'ShipStation' },
    connections: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    defaults: { type: Object, default: () => ({}) },
    urls: { type: Object, required: true },
});

const adding = ref(props.connections.length === 0);
const editing = ref(null);
const orderNumbers = reactive({});
const pushErrors = reactive({});

const resources = ['stores', 'orders', 'shipments'];
const canSync = (connection) => ['healthy', 'degraded'].includes(connection.health.state);

const sync = (connection, resource, mode = 'manual') => post(action(props.urls, `connections/${connection.id}/sync`), { resource, mode });
const test = (connection) => post(action(props.urls, `connections/${connection.id}/test`));
const resume = (connection) => post(action(props.urls, `connections/${connection.id}/resume`));
const pushOrder = (connection) =>
    post(
        action(props.urls, `connections/${connection.id}/push-order`),
        { order_number: orderNumbers[connection.id] ?? '' },
        {
            onError: (bag) => {
                pushErrors[connection.id] = Object.values(bag)[0];
            },
            onSuccess: () => {
                delete pushErrors[connection.id];
                orderNumbers[connection.id] = '';
            },
        },
    );
const disconnect = (connection) => {
    if (window.confirm(t('connection.confirmDisconnect', { name: connection.name }))) {
        post(action(props.urls, `connections/${connection.id}/delete`), {}, { preserveState: false });
    }
};
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="shipstation-page">
            <PageHeader :title="t('overview.title')" :description="t('overview.description')">
                <template #actions>
                    <Button v-if="canManage && connections.length && !adding" variant="default" @click="adding = true">{{ t('overview.connectAnother') }}</Button>
                </template>
            </PageHeader>

            <ShipStationNav :urls="urls" current="overview" />

            <Card v-if="adding && canManage">
                <div class="shipstation-page">
                    <div>
                        <h2 class="shipstation-title">{{ t('overview.connect') }}</h2>
                        <p class="shipstation-muted">{{ t('overview.setupHint') }}</p>
                    </div>
                    <ConnectionForm :action="urls.connections" :defaults="defaults" @done="adding = false" />
                </div>
            </Card>

            <Card v-if="!connections.length && !adding">
                <p class="shipstation-empty">{{ canManage ? t('overview.empty') : t('overview.emptyReadOnly') }}</p>
            </Card>

            <Card v-for="connection in connections" :key="connection.id">
                <div class="shipstation-page">
                    <div class="shipstation-spread">
                        <div>
                            <div class="shipstation-row">
                                <h2 class="shipstation-title">{{ connection.name }}</h2>
                                <Badge :variant="stateVariant(connection.health.state)" dot>{{ t(`states.${connection.health.state}`) }}</Badge>
                            </div>
                            <p class="shipstation-muted">
                                <span v-if="connection.stores !== null">{{ t('overview.stores', { count: connection.stores }) }}</span>
                                <span v-if="connection.store_names.length"> · {{ connection.store_names.join(', ') }}</span>
                            </p>
                            <p class="shipstation-faint">
                                {{ t('overview.trigger', { trigger: t(`triggers.${connection.settings.push_trigger}`) }) }}
                                <span v-if="connection.last_tested_at"> · {{ t('connection.lastTested', { time: ago(connection.last_tested_at) }) }}</span>
                            </p>
                        </div>
                        <div v-if="canManage" class="shipstation-row">
                            <Button variant="secondary" size="sm" @click="test(connection)">{{ t('connection.test') }}</Button>
                            <Button variant="secondary" size="sm" @click="editing = editing === connection.id ? null : connection.id">{{ t('connection.edit') }}</Button>
                            <Button variant="ghost" size="sm" @click="disconnect(connection)">{{ t('connection.disconnect') }}</Button>
                        </div>
                    </div>

                    <div class="shipstation-tiles">
                        <StatTile
                            :label="t('health.lastSync')"
                            :value="connection.health.last_sync_at ? ago(connection.health.last_sync_at) : t('health.never')"
                            :hint="connection.health.last_sync_status ? t(`runStatus.${connection.health.last_sync_status}`) : null"
                        />
                        <StatTile :label="t('health.pushed')" :value="connection.counts.orders" :hint="t('health.pushedHint')" />
                        <StatTile :label="t('health.shipments')" :value="connection.counts.shipments" :hint="t('health.shipmentsHint')" />
                        <StatTile :label="t('health.queue')" :value="connection.health.queue_depth" :hint="t('health.queueHint', connection.health.queue)" />
                        <StatTile
                            :label="t('health.errorRate')"
                            :value="`${connection.health.error_rate}%`"
                            :hint="t('health.errorRateHint', { failed: connection.health.failed_runs_24h, total: connection.health.runs_24h })"
                        />
                        <StatTile :label="t('health.failed')" :value="connection.health.open_dead_letters" :hint="t('health.failedHint')" />
                    </div>

                    <div v-if="connection.health.paused_until" class="shipstation-notice shipstation-spread">
                        <span>{{ t('connection.pausedUntil', { time: when(connection.health.paused_until) }) }}</span>
                        <Button v-if="canManage" size="sm" variant="secondary" @click="resume(connection)">{{ t('connection.resume') }}</Button>
                    </div>

                    <div v-if="connection.health.last_error && connection.health.state !== 'healthy'" class="shipstation-notice shipstation-notice--danger">
                        <strong>{{ t('connection.lastError') }}:</strong> {{ connection.health.last_error }}
                    </div>

                    <div v-if="connection.counts.unmapped" class="shipstation-notice">
                        {{ t('overview.unmapped', { count: connection.counts.unmapped }) }}
                        <Link class="shipstation-link" :href="`${urls.mappings}?connection=${connection.id}&entity=warehouse`">{{ t('overview.mapNow') }}</Link>
                    </div>

                    <div class="shipstation-form">
                        <div class="shipstation-field">
                            <span class="shipstation-label">{{ t('connection.webhookUrl') }}</span>
                            <span class="shipstation-mono">{{ connection.webhook_url }}</span>
                            <span class="shipstation-faint">
                                {{
                                    connection.webhooks_registered_at
                                        ? `${t('connection.webhooksRegistered')} ${ago(connection.webhooks_registered_at)}`
                                        : connection.webhook_public
                                          ? t('connection.webhooksPending')
                                          : t('connection.webhooksMissing')
                                }}
                            </span>
                        </div>
                        <div class="shipstation-field">
                            <span class="shipstation-label">{{ t('connection.credentials') }}</span>
                            <span>{{ connection.has_api_key && connection.has_api_secret ? t('connection.credentialsSet') : t('connection.credentialsMissing') }}</span>
                        </div>
                    </div>

                    <div v-if="canManage" class="shipstation-form">
                        <div class="shipstation-field">
                            <span class="shipstation-label">{{ t('connection.sync') }}</span>
                            <div class="shipstation-row">
                                <Button size="sm" :disabled="!canSync(connection)" @click="sync(connection, 'all', 'initial')">{{ t('connection.initialSync') }}</Button>
                                <Button v-for="resource in resources" :key="resource" size="sm" variant="outline" :disabled="!canSync(connection)" @click="sync(connection, resource)">
                                    {{ t('connection.resync', { resource: t(`resources.${resource}`) }) }}
                                </Button>
                            </div>
                        </div>
                        <form class="shipstation-field" @submit.prevent="pushOrder(connection)">
                            <label class="shipstation-label" :for="`shipstation-push-${connection.id}`">{{ t('connection.pushOrder') }}</label>
                            <div class="shipstation-row">
                                <input
                                    :id="`shipstation-push-${connection.id}`"
                                    v-model="orderNumbers[connection.id]"
                                    class="shipstation-input shipstation-input--compact"
                                    type="text"
                                    autocomplete="off"
                                    :placeholder="t('connection.orderNumber')"
                                    required
                                />
                                <Button type="submit" size="sm" variant="secondary" :disabled="!canSync(connection)">{{ t('connection.push') }}</Button>
                            </div>
                            <span class="shipstation-faint">{{ t('connection.pushOrderHint') }}</span>
                            <span v-if="pushErrors[connection.id]" class="shipstation-error">{{ pushErrors[connection.id] }}</span>
                        </form>
                    </div>

                    <div class="shipstation-row">
                        <Link class="shipstation-link shipstation-muted" :href="`${urls.mappings}?connection=${connection.id}`">{{ t('nav.mappings') }}</Link>
                        <Link class="shipstation-link shipstation-muted" :href="`${urls.activity}?connection=${connection.id}`">{{ t('nav.activity') }}</Link>
                    </div>

                    <ConnectionForm
                        v-if="editing === connection.id"
                        :action="`${urls.actions}/connections/${connection.id}`"
                        :connection="connection"
                        @done="editing = null"
                    />
                </div>
            </Card>
        </div>
    </AppLayout>
</template>
