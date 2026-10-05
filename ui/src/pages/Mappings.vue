<script setup>
// Which ShipStation record stands for which Inventoros record: pushed
// orders, recorded shipments, and the stores and ship-from warehouses
// mapped to Inventoros warehouses.
import { reactive, ref } from 'vue';
import { t } from '../i18n.js';
import { action, ago, mappingVariant, post, withQuery } from '../lib/shared.js';
import ShipStationNav from '../components/ShipStationNav.vue';

const {
    layouts: { AppLayout },
    Inertia: { Head, Link, router },
    ui: { PageHeader, Card, Badge, Button },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'ShipStation mappings' },
    connections: { type: Array, default: () => [] },
    connection: { type: Object, default: null },
    entity: { type: String, default: 'order' },
    status: { type: String, default: null },
    search: { type: String, default: '' },
    rows: { type: Array, default: () => [] },
    counts: { type: Object, default: () => ({}) },
    pagination: { type: Object, default: () => ({ page: 1, perPage: 50, total: 0 }) },
    warehouses: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    urls: { type: Object, required: true },
});

const entities = [
    ['order', 'mappings.orders'],
    ['shipment', 'mappings.shipments'],
    ['store', 'mappings.stores'],
    ['warehouse', 'mappings.warehouses'],
];
const statuses = ['conflict', 'suggested', 'pending', 'mapped', 'ignored'];
const linkable = () => props.entity === 'store' || props.entity === 'warehouse';

const query = ref(props.search);
const errors = reactive({});
const choices = reactive(
    Object.fromEntries(
        props.rows.map((row) => [row.id, row.internal_type === 'default' ? 'default' : row.internal_id ? String(row.internal_id) : '']),
    ),
);

const go = (params) => router.get(withQuery(window.location.href, { page: null, ...params }), {}, { preserveScroll: true });
const totalPages = () => Math.max(1, Math.ceil(props.pagination.total / props.pagination.perPage));
const total = () => Object.values(props.counts).reduce((sum, count) => sum + count, 0);

const run = (row, verb, data = {}) =>
    post(action(props.urls, `mappings/${row.id}/${verb}`), data, {
        onError: (bag) => {
            errors[row.id] = Object.values(bag)[0];
        },
        onSuccess: () => {
            delete errors[row.id];
        },
    });

const save = (row) => run(row, 'link', { warehouse_id: choices[row.id] });
const ssStatus = (value) => (value ? t(`ssStatus.${value}`) : '');
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="shipstation-page">
            <PageHeader :title="t('mappings.title')" :description="t('mappings.description')" />

            <ShipStationNav :urls="urls" current="mappings" :connection="connection?.id ?? null" />

            <Card v-if="!connection">
                <p class="shipstation-empty">{{ t('mappings.noStore') }}</p>
            </Card>

            <template v-else>
                <div class="shipstation-spread">
                    <div class="shipstation-row">
                        <label v-if="connections.length > 1" class="shipstation-row">
                            <span class="shipstation-label">{{ t('mappings.account') }}</span>
                            <select class="shipstation-select" :value="connection.id" @change="go({ connection: $event.target.value, status: null, search: null })">
                                <option v-for="item in connections" :key="item.id" :value="item.id">{{ item.name }}</option>
                            </select>
                        </label>
                        <div class="shipstation-chips" role="tablist">
                            <Link
                                v-for="[value, label] in entities"
                                :key="value"
                                class="shipstation-chip"
                                role="tab"
                                :aria-current="entity === value ? 'true' : null"
                                :href="withQuery(urls.mappings, { connection: connection.id, entity: value })"
                                preserve-scroll
                            >
                                {{ t(label) }}
                            </Link>
                        </div>
                    </div>
                    <form class="shipstation-row" role="search" @submit.prevent="go({ search: query })">
                        <label class="shipstation-visually-hidden" for="shipstation-map-search">{{ t('mappings.search') }}</label>
                        <input id="shipstation-map-search" v-model="query" class="shipstation-input shipstation-input--compact" type="search" :placeholder="t('mappings.search')" />
                    </form>
                </div>

                <div class="shipstation-chips">
                    <button type="button" class="shipstation-chip" :aria-current="status === null ? 'true' : null" @click="go({ status: null })">
                        {{ t('mappings.all') }} ({{ total() }})
                    </button>
                    <button
                        v-for="value in statuses.filter((s) => counts[s])"
                        :key="value"
                        type="button"
                        class="shipstation-chip"
                        :aria-current="status === value ? 'true' : null"
                        @click="go({ status: value })"
                    >
                        {{ t(`statuses.${value}`) }} ({{ counts[value] }})
                    </button>
                </div>

                <p class="shipstation-muted">{{ t(`mappings.hints.${entity}`) }}</p>

                <div class="shipstation-table-wrap">
                    <table v-if="rows.length" class="shipstation-table">
                        <thead>
                            <tr>
                                <th>{{ t('mappings.shipstation') }}</th>
                                <th>{{ t('mappings.inventoros') }}</th>
                                <th>{{ t('mappings.status') }}</th>
                                <th v-if="canManage">{{ t('mappings.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id">
                                <td>
                                    <div>{{ row.external_label || row.external_id }}</div>
                                    <div class="shipstation-faint">
                                        <span v-if="row.entity === 'order'" class="shipstation-mono">{{ t('mappings.orderKey') }} {{ row.external_id }}</span>
                                        <span v-else class="shipstation-mono">#{{ row.external_id }}</span>
                                        <span v-if="row.ss_order_id"> · {{ t('mappings.ssOrder', { id: row.ss_order_id }) }}</span>
                                        <span v-if="row.ss_status"> · {{ ssStatus(row.ss_status) }}</span>
                                        <span v-if="row.marketplace"> · {{ row.marketplace }}</span>
                                        <span v-if="row.is_default"> · {{ t('mappings.ssDefault') }}</span>
                                    </div>
                                </td>
                                <td>
                                    <template v-if="row.internal">
                                        <Link v-if="row.internal.url" class="shipstation-link" :href="row.internal.url">{{ row.internal.label }}</Link>
                                        <span v-else-if="row.internal.label === 'default'">{{ t('mappings.defaultStore') }}</span>
                                        <span v-else>{{ row.internal.label }}</span>
                                        <div class="shipstation-faint">
                                            <span v-if="row.internal.shipment">{{ t('mappings.shipmentNumber', { id: row.internal.shipment }) }} · </span>
                                            <span v-if="row.internal.status">{{ row.internal.status }}</span>
                                            <span v-if="row.internal.carrier"> · {{ row.internal.carrier }}</span>
                                            <span v-if="row.internal.tracking">
                                                ·
                                                <a v-if="row.internal.tracking_url" class="shipstation-link shipstation-mono" :href="row.internal.tracking_url" target="_blank" rel="noopener noreferrer">{{ row.internal.tracking }}</a>
                                                <span v-else class="shipstation-mono">{{ row.internal.tracking }}</span>
                                            </span>
                                            <span v-if="row.entity === 'order' && row.shipments"> · {{ t('mappings.shipmentCount', { count: row.shipments }) }}</span>
                                        </div>
                                    </template>
                                    <span v-else class="shipstation-faint">{{ row.reason || t('mappings.none') }}</span>
                                </td>
                                <td>
                                    <Badge :variant="mappingVariant(row.status)">{{ t(`statuses.${row.status}`) }}</Badge>
                                    <div v-if="row.synced_at" class="shipstation-faint">{{ ago(row.synced_at) }}</div>
                                </td>
                                <td v-if="canManage">
                                    <form v-if="linkable()" class="shipstation-row" @submit.prevent="save(row)">
                                        <label class="shipstation-visually-hidden" :for="`shipstation-wh-${row.id}`">{{ t('mappings.warehouse') }}</label>
                                        <select :id="`shipstation-wh-${row.id}`" v-model="choices[row.id]" class="shipstation-select shipstation-input--compact" required>
                                            <option value="" disabled>{{ t('mappings.warehouse') }}</option>
                                            <option v-if="row.entity === 'store'" value="default">{{ t('mappings.defaultStore') }}</option>
                                            <option v-for="warehouse in warehouses" :key="warehouse.id" :value="String(warehouse.id)">{{ warehouse.name }}</option>
                                        </select>
                                        <Button type="submit" size="xs" variant="secondary">{{ t('mappings.save') }}</Button>
                                        <Button v-if="row.status === 'suggested'" size="xs" @click="run(row, 'confirm')">{{ t('mappings.confirm') }}</Button>
                                        <Button v-if="row.internal_id !== null || row.internal_type" size="xs" variant="ghost" @click="run(row, 'reset')">{{ t('mappings.reset') }}</Button>
                                    </form>
                                    <div v-else-if="row.status === 'mapped'" class="shipstation-row">
                                        <Button size="xs" variant="secondary" @click="run(row, 'resync')">{{ row.entity === 'order' ? t('mappings.repush') : t('mappings.refetch') }}</Button>
                                    </div>
                                    <p v-if="errors[row.id]" class="shipstation-error">{{ errors[row.id] }}</p>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="shipstation-empty">{{ t(`mappings.empty.${entity}`) }}</p>
                </div>

                <div v-if="totalPages() > 1" class="shipstation-row">
                    <Button size="sm" variant="secondary" :disabled="pagination.page <= 1" @click="go({ page: pagination.page - 1 })">{{ t('mappings.previous') }}</Button>
                    <span class="shipstation-muted">{{ t('mappings.page', { page: pagination.page, pages: totalPages() }) }}</span>
                    <Button size="sm" variant="secondary" :disabled="pagination.page >= totalPages()" @click="go({ page: pagination.page + 1 })">{{ t('mappings.next') }}</Button>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
