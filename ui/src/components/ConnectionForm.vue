<script setup>
// Connect a ShipStation account, or change a connected account's settings.
// Credentials are write-only: the page never receives them, and blank
// fields keep them.
import { t } from '../i18n.js';

const { useForm } = window.Inventoros.Inertia;
const { PrimaryButton, SecondaryButton } = window.Inventoros.ui;

const props = defineProps({
    action: { type: String, required: true },
    connection: { type: Object, default: null },
    defaults: { type: Object, default: () => ({}) },
});

const emit = defineEmits(['done']);

const settings = props.connection?.settings ?? props.defaults;
const today = new Date().toISOString().slice(0, 10);
const editing = props.connection !== null;
const prefix = editing ? `shipstation-conn-${props.connection.id}` : 'shipstation-new';
const triggers = ['processing', 'approved', 'manual'];

const form = useForm({
    name: props.connection?.name ?? '',
    api_key: '',
    api_secret: '',
    push_trigger: settings.push_trigger ?? 'processing',
    push_cancellations: settings.push_cancellations ?? true,
    push_shipped: settings.push_shipped ?? true,
    only_mapped_warehouses: settings.only_mapped_warehouses ?? false,
    import_shipments: settings.import_shipments ?? true,
    notify_customer: settings.notify_customer ?? false,
    shipments_since: settings.shipments_since ?? today,
    order_key_prefix: settings.order_key_prefix ?? '',
});

const submit = () => {
    form.post(props.action, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset('api_key', 'api_secret');
            emit('done');
        },
    });
};
</script>

<template>
    <form class="shipstation-form" @submit.prevent="submit">
        <div class="shipstation-field">
            <label class="shipstation-label" :for="`${prefix}-name`">{{ t('form.name') }}</label>
            <input :id="`${prefix}-name`" v-model="form.name" class="shipstation-input" type="text" maxlength="120" required :placeholder="t('form.namePlaceholder')" />
            <p v-if="form.errors.name" class="shipstation-error">{{ form.errors.name }}</p>
        </div>

        <div class="shipstation-field">
            <label class="shipstation-label" :for="`${prefix}-key`">{{ t('form.apiKey') }}</label>
            <input :id="`${prefix}-key`" v-model="form.api_key" class="shipstation-input" type="password" autocomplete="new-password" spellcheck="false" :required="!editing" />
            <p class="shipstation-faint">{{ editing ? t('form.keepSecret') : t('form.apiKeyHint') }}</p>
            <p v-if="form.errors.api_key" class="shipstation-error">{{ form.errors.api_key }}</p>
        </div>

        <div class="shipstation-field">
            <label class="shipstation-label" :for="`${prefix}-secret`">{{ t('form.apiSecret') }}</label>
            <input :id="`${prefix}-secret`" v-model="form.api_secret" class="shipstation-input" type="password" autocomplete="new-password" spellcheck="false" :required="!editing" />
            <p class="shipstation-faint">{{ editing ? t('form.keepSecret') : t('form.apiSecretHint') }}</p>
            <p v-if="form.errors.api_secret" class="shipstation-error">{{ form.errors.api_secret }}</p>
        </div>

        <div class="shipstation-field">
            <label class="shipstation-label" :for="`${prefix}-trigger`">{{ t('form.trigger') }}</label>
            <select :id="`${prefix}-trigger`" v-model="form.push_trigger" class="shipstation-select">
                <option v-for="value in triggers" :key="value" :value="value">{{ t(`form.triggers.${value}`) }}</option>
            </select>
            <p v-if="form.errors.push_trigger" class="shipstation-error">{{ form.errors.push_trigger }}</p>
        </div>

        <div class="shipstation-field">
            <span class="shipstation-label">{{ t('form.orders') }}</span>
            <label class="shipstation-check">
                <input v-model="form.push_cancellations" type="checkbox" />
                {{ t('form.pushCancellations') }}
            </label>
            <label class="shipstation-check">
                <input v-model="form.push_shipped" type="checkbox" />
                {{ t('form.pushShipped') }}
            </label>
            <label class="shipstation-check">
                <input v-model="form.only_mapped_warehouses" type="checkbox" />
                {{ t('form.onlyMappedWarehouses') }}
            </label>
        </div>

        <div class="shipstation-field">
            <span class="shipstation-label">{{ t('form.shipments') }}</span>
            <label class="shipstation-check">
                <input v-model="form.import_shipments" type="checkbox" />
                {{ t('form.importShipments') }}
            </label>
            <label class="shipstation-check">
                <input v-model="form.notify_customer" type="checkbox" :disabled="!form.import_shipments" />
                {{ t('form.notifyCustomer') }}
            </label>
        </div>

        <div class="shipstation-field">
            <label class="shipstation-label" :for="`${prefix}-since`">{{ t('form.shipmentsSince') }}</label>
            <input :id="`${prefix}-since`" v-model="form.shipments_since" class="shipstation-input" type="date" :disabled="!form.import_shipments" />
            <p v-if="form.errors.shipments_since" class="shipstation-error">{{ form.errors.shipments_since }}</p>
        </div>

        <div class="shipstation-field">
            <label class="shipstation-label" :for="`${prefix}-prefix`">{{ t('form.orderKeyPrefix') }}</label>
            <input :id="`${prefix}-prefix`" v-model="form.order_key_prefix" class="shipstation-input" type="text" maxlength="20" autocomplete="off" spellcheck="false" />
            <p class="shipstation-faint">{{ t('form.orderKeyPrefixHint') }}</p>
            <p v-if="form.errors.order_key_prefix" class="shipstation-error">{{ form.errors.order_key_prefix }}</p>
        </div>

        <div class="shipstation-field shipstation-field--wide">
            <div class="shipstation-row">
                <PrimaryButton type="submit" :disabled="form.processing">{{ editing ? t('form.save') : t('form.saveAndTest') }}</PrimaryButton>
                <SecondaryButton type="button" @click="emit('done')">{{ t('form.cancel') }}</SecondaryButton>
            </div>
        </div>
    </form>
</template>
