<script setup>
import DangerButton from '@/components/DangerButton.vue';
import InputError from '@/components/InputError.vue';
import InputLabel from '@/components/InputLabel.vue';
import PrimaryButton from '@/components/PrimaryButton.vue';
import TextInput from '@/components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    credential: {
        type: Object,
        required: true,
    },
});

const saved = computed(() => Boolean(props.credential?.saved));

const form = useForm({
    identifier: props.credential?.identifier ?? '',
    password: '',
});

const removeForm = useForm({});

const formatDate = (value) => {
    if (!value) {
        return null;
    }

    try {
        return new Date(value).toLocaleString();
    } catch {
        return value;
    }
};

const save = () => {
    form.put(route('portal.profile.pathao-credential.update'), {
        preserveScroll: true,
        onFinish: () => form.reset('password'),
    });
};

const remove = () => {
    if (!confirm('Remove your Pathao login from WooEasyLife?')) {
        return;
    }

    removeForm.delete(route('portal.profile.pathao-credential.destroy'), {
        preserveScroll: true,
        onSuccess: () => {
            form.identifier = '';
            form.password = '';
        },
    });
};
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">Pathao fraud-check login</h2>

            <p class="mt-1 text-sm text-gray-600">
                Add your Pathao merchant login (the one you use on merchant.pathao.com).
                WooEasyLife uses it, together with its own accounts, to look up
                customers' Pathao delivery history in fraud checks for all stores.
                Your password is stored encrypted and is never shown again.
            </p>
        </header>

        <div
            v-if="saved"
            class="mt-4 rounded-lg border border-gray-200 px-4 py-3 text-sm text-gray-700"
        >
            <p>
                Saved login: <span class="font-mono">{{ credential.identifier }}</span>
            </p>
            <p v-if="!credential.is_active" class="mt-1 text-amber-600">
                Paused by WooEasyLife for now, so it is not used in checks.
            </p>
            <p v-else-if="credential.last_error" class="mt-1 text-rose-500">
                Last problem: {{ credential.last_error }}. If you changed your Pathao
                password, save the new one below.
            </p>
            <p v-else-if="credential.last_success_at" class="mt-1 text-emerald-600">
                Last used successfully {{ formatDate(credential.last_success_at) }}.
            </p>
            <p v-else class="mt-1 text-gray-500">
                Login checked. It will be used in the next fraud checks.
            </p>
        </div>

        <form class="mt-6 space-y-6" @submit.prevent="save">
            <div>
                <InputLabel for="pathao_identifier" value="Pathao merchant email or phone" />

                <TextInput
                    id="pathao_identifier"
                    v-model="form.identifier"
                    type="text"
                    class="mt-1 block w-full"
                    placeholder="merchant@example.com or 01XXXXXXXXX"
                    autocomplete="off"
                    required
                />

                <InputError class="mt-2" :message="form.errors.identifier" />
            </div>

            <div>
                <InputLabel for="pathao_password" value="Pathao password" />

                <TextInput
                    id="pathao_password"
                    v-model="form.password"
                    type="password"
                    class="mt-1 block w-full"
                    autocomplete="new-password"
                    required
                />

                <p class="mt-1 text-xs text-gray-500">
                    We check this login with Pathao before saving.
                    <span v-if="saved">Enter the password again to change anything.</span>
                </p>

                <InputError class="mt-2" :message="form.errors.password" />
            </div>

            <div class="flex flex-wrap items-center gap-4">
                <PrimaryButton :disabled="form.processing">
                    {{ form.processing ? 'Checking…' : (saved ? 'Update' : 'Save') }}
                </PrimaryButton>

                <DangerButton
                    v-if="saved"
                    type="button"
                    :disabled="removeForm.processing"
                    @click="remove"
                >
                    Remove
                </DangerButton>

                <Transition
                    enter-active-class="transition ease-in-out"
                    enter-from-class="opacity-0"
                    leave-active-class="transition ease-in-out"
                    leave-to-class="opacity-0"
                >
                    <p v-if="form.recentlySuccessful" class="text-sm text-gray-600">Saved.</p>
                </Transition>
            </div>
        </form>
    </section>
</template>
