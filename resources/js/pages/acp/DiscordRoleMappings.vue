<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { CircleAlert, Info } from '@lucide/vue';
import { toast } from 'vue-sonner';

import AppLayout from '@/layouts/AppLayout.vue';
import AdminLayout from '@/layouts/acp/AdminLayout.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { type BreadcrumbItem } from '@/types';
import { discordAdminApi, type DiscordGuildRole, type DiscordRoleMapping } from '@/lib/discord-api';

const props = defineProps<{
    /** Whether the server will take changes from this person. */
    canEdit: boolean;
    spatieRoles: string[];
    /** Roles whose mappings this person may look at and not change. */
    lockedRoles: string[];
    /** Whether DISCORD_GUILD_ID and DISCORD_BOT_TOKEN are set; when they are not there is nothing to ask Discord for. */
    discordConfigured: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Discord role mappings', href: '/acp/discord/role-mappings' }];

const canChange = (mapping: DiscordRoleMapping) => props.canEdit && !props.lockedRoles.includes(mapping.spatie_role_name);

const mappings = ref<DiscordRoleMapping[]>([]);
const discordRoles = ref<DiscordGuildRole[]>([]);
const loading = ref(true);
/** Why the mappings could not be loaded; null while they have not failed. */
const mappingsError = ref<string | null>(null);
const saving = ref(false);

// A mapping is added only to a list that has arrived. One still on its way may be older than the new mapping and would replace the list
// that holds it, and after a failure the page does not know what is mapped.
const mappingsReady = computed(() => !loading.value && mappingsError.value === null);

/** Only a person who can add a mapping uses the roles, and only a site with a server and a bot token can be asked for them. */
const needsRoles = computed(() => props.discordConfigured && props.canEdit);
const rolesLoading = ref(needsRoles.value);
/** Why the roles could not be loaded; null while they have not failed. */
const rolesError = ref<string | null>(null);

const form = ref({
    spatie_role_name: '',
    discord_role_id: '',
    sync_to_discord: true,
    sync_from_discord: false,
});

const discordRoleOptions = computed(() =>
    discordRoles.value.map((role) => ({
        value: role.id,
        label: role.name,
    })),
);

const rolePlaceholder = computed(() => {
    if (!props.discordConfigured) {
        return 'Discord is not set up';
    }

    if (rolesLoading.value) {
        return 'Loading Discord roles…';
    }

    return rolesError.value === null ? 'Select Discord role' : 'Discord roles unavailable';
});

/** What the site said went wrong, cut short: the answer of a proxy that is down can be a whole page. */
const reasonFor = (error: unknown): string => {
    const text = error instanceof Error ? error.message.trim() : '';

    if (text === '') {
        return 'No reason was given.';
    }

    return text.length > 240 ? `${text.slice(0, 240)}…` : text;
};

const loadMappings = async () => {
    loading.value = true;
    mappingsError.value = null;

    try {
        mappings.value = (await discordAdminApi.listRoleMappings()).data;
    } catch (error) {
        mappingsError.value = reasonFor(error);
    } finally {
        loading.value = false;
    }
};

// Discord is asked on its own, apart from the mappings: it can be slow or down, and the mappings are the site's own.
const loadRoles = async () => {
    if (!needsRoles.value) {
        return;
    }

    rolesLoading.value = true;
    rolesError.value = null;

    try {
        discordRoles.value = (await discordAdminApi.listDiscordRoles()).data;
    } catch (error) {
        discordRoles.value = [];
        rolesError.value = reasonFor(error);
    } finally {
        rolesLoading.value = false;
    }
};

const createMapping = async () => {
    if (!form.value.spatie_role_name || !form.value.discord_role_id) {
        toast.error('Choose a Spatie role and a Discord role.');

        return;
    }

    saving.value = true;

    try {
        const response = await discordAdminApi.createRoleMapping(form.value);
        mappings.value = [...mappings.value, response.data].sort((a, b) => a.spatie_role_name.localeCompare(b.spatie_role_name));
        form.value.discord_role_id = '';
        toast.success('Role mapping created.');
    } catch (error) {
        toast.error(error instanceof Error ? error.message : 'Unable to create mapping.');
    } finally {
        saving.value = false;
    }
};

const updateMapping = async (mapping: DiscordRoleMapping, patch: Partial<DiscordRoleMapping>) => {
    try {
        const response = await discordAdminApi.updateRoleMapping(mapping.id, patch);
        mappings.value = mappings.value.map((row) => (row.id === mapping.id ? response.data : row));
    } catch (error) {
        toast.error(error instanceof Error ? error.message : 'Unable to update mapping.');
    }
};

const deleteMapping = async (mapping: DiscordRoleMapping) => {
    try {
        await discordAdminApi.deleteRoleMapping(mapping.id);
        mappings.value = mappings.value.filter((row) => row.id !== mapping.id);
        toast.success('Mapping removed.');
    } catch (error) {
        toast.error(error instanceof Error ? error.message : 'Unable to delete mapping.');
    }
};

onMounted(() => {
    loadMappings();
    loadRoles();
});
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Discord role mappings" />

        <AdminLayout title="Discord role mappings">
            <div class="flex flex-col gap-6">
                <Card v-if="canEdit">
                    <CardHeader>
                        <CardTitle>Add mapping</CardTitle>
                        <CardDescription>Map Spatie roles to Discord guild roles for automated sync.</CardDescription>
                    </CardHeader>
                    <CardContent class="grid gap-4 md:grid-cols-2">
                        <Alert v-if="!discordConfigured" id="discord-not-set-up" class="md:col-span-2">
                            <Info class="size-4" />
                            <AlertTitle>Discord is not set up on this site</AlertTitle>
                            <AlertDescription>
                                <p>
                                    A mapping names a role of your Discord server, and the list of those roles comes from Discord. Set
                                    <code class="text-xs">DISCORD_BOT_TOKEN</code> and <code class="text-xs">DISCORD_GUILD_ID</code> in the site's
                                    <code class="text-xs">.env</code>, then open this page again. docs/discord-companion.md says where to find both.
                                </p>
                            </AlertDescription>
                        </Alert>
                        <div class="flex flex-col gap-2">
                            <Label for="spatie-role">Spatie role</Label>
                            <select
                                id="spatie-role"
                                v-model="form.spatie_role_name"
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs"
                            >
                                <option value="" disabled>Select role</option>
                                <option v-for="role in props.spatieRoles" :key="role" :value="role">{{ role }}</option>
                            </select>
                        </div>
                        <div class="flex flex-col gap-2">
                            <Label for="discord-role">Discord role</Label>
                            <select
                                id="discord-role"
                                v-model="form.discord_role_id"
                                :disabled="!discordConfigured"
                                :aria-busy="rolesLoading"
                                :aria-describedby="
                                    !discordConfigured ? 'discord-not-set-up' : rolesError === null ? undefined : 'discord-roles-error'
                                "
                                class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-xs"
                            >
                                <option value="" disabled>{{ rolePlaceholder }}</option>
                                <option v-for="role in discordRoleOptions" :key="role.value" :value="role.value">
                                    {{ role.label }}
                                </option>
                            </select>
                        </div>
                        <Alert v-if="rolesError !== null" id="discord-roles-error" variant="destructive" class="md:col-span-2">
                            <CircleAlert class="size-4" />
                            <AlertTitle>The Discord roles could not be loaded</AlertTitle>
                            <AlertDescription>
                                <p>{{ rolesError }}</p>
                                <p>
                                    The mappings you already have are not affected. Check that the bot token and the server ID are right and that this
                                    site can reach Discord, then try again.
                                </p>
                                <Button type="button" variant="outline" size="sm" class="mt-2" @click="loadRoles">Try again</Button>
                            </AlertDescription>
                        </Alert>
                        <div class="flex items-center gap-2">
                            <Switch id="sync-to" v-model="form.sync_to_discord" />
                            <Label for="sync-to">Sync to Discord</Label>
                        </div>
                        <div class="flex items-center gap-2">
                            <Switch id="sync-from" v-model="form.sync_from_discord" />
                            <Label for="sync-from">Sync from Discord (phase 3)</Label>
                        </div>
                        <div class="md:col-span-2">
                            <Button
                                type="button"
                                :disabled="saving || !mappingsReady || !discordConfigured"
                                :aria-describedby="
                                    !discordConfigured ? 'discord-not-set-up' : mappingsError === null ? undefined : 'discord-mappings-error'
                                "
                                @click="createMapping"
                            >
                                Add mapping
                            </Button>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Current mappings</CardTitle>
                        <CardDescription v-if="loading">Loading…</CardDescription>
                        <CardDescription v-else-if="!canEdit">Changing these needs the system.acp.edit permission.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Alert v-if="mappingsError !== null" id="discord-mappings-error" variant="destructive">
                            <CircleAlert class="size-4" />
                            <AlertTitle>The mappings could not be loaded</AlertTitle>
                            <AlertDescription>
                                <p>{{ mappingsError }}</p>
                                <p v-if="canEdit">Adding a mapping waits until they have loaded.</p>
                                <Button type="button" variant="outline" size="sm" class="mt-2" @click="loadMappings">Try again</Button>
                            </AlertDescription>
                        </Alert>
                        <Table v-else-if="!loading && mappings.length">
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Spatie role</TableHead>
                                    <TableHead>Discord role ID</TableHead>
                                    <TableHead>To Discord</TableHead>
                                    <TableHead>From Discord</TableHead>
                                    <TableHead class="text-right">Actions</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                <TableRow v-for="mapping in mappings" :key="mapping.id">
                                    <TableCell>{{ mapping.spatie_role_name }}</TableCell>
                                    <TableCell class="font-mono text-xs">{{ mapping.discord_role_id }}</TableCell>
                                    <TableCell>
                                        <Switch
                                            :aria-label="`Sync ${mapping.spatie_role_name} to Discord`"
                                            :model-value="mapping.sync_to_discord"
                                            :disabled="!canChange(mapping)"
                                            @update:model-value="(value: boolean) => updateMapping(mapping, { sync_to_discord: value })"
                                        />
                                    </TableCell>
                                    <TableCell>
                                        <Switch
                                            :aria-label="`Sync ${mapping.spatie_role_name} from Discord`"
                                            :model-value="mapping.sync_from_discord"
                                            :disabled="!canChange(mapping)"
                                            @update:model-value="(value: boolean) => updateMapping(mapping, { sync_from_discord: value })"
                                        />
                                    </TableCell>
                                    <TableCell class="text-right">
                                        <Button v-if="canChange(mapping)" variant="destructive" size="sm" @click="deleteMapping(mapping)">
                                            Delete
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            </TableBody>
                        </Table>
                        <p v-else-if="!loading" class="text-sm text-muted-foreground">No mappings yet.</p>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    </AppLayout>
</template>
