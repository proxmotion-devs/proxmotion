<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    screenLinks,
    usePermissions,
    type NodeDetailsProps,
} from '@proxmotion/theme-sdk';
import { Button } from '@/components/ui/button';

/** Opens the plan for emptying a node, or one of its storages (docs/adr/0093). */
defineProps<{
    node: NodeDetailsProps['node'];
    servers: number;
    storages: NodeDetailsProps['storages'];
}>();
const { can } = usePermissions();
</script>

<template>
    <div class="flex flex-wrap gap-2" data-test="node-evacuation">
        <Button variant="outline" size="sm" as-child>
            <Link :href="screenLinks.maintenanceWindows(node.uuid)">{{
                $t('Maintenance windows')
            }}</Link>
        </Button>
        <Button
            v-if="servers > 0 && can('nodes.evacuate')"
            variant="outline"
            size="sm"
            as-child
        >
            <Link :href="screenLinks.emptyNode(node.uuid)">{{
                $t('Move all servers off this node')
            }}</Link>
        </Button>
        <template v-if="can('servers.disk_move')">
            <Button
                v-for="storage in storages.filter(
                    (item) => (item.servers?.length ?? 0) > 0,
                )"
                :key="storage.id"
                variant="outline"
                size="sm"
                as-child
            >
                <Link
                    :href="screenLinks.emptyStorage(node.uuid, storage.name)"
                    >{{
                        $t('Move all disks off :storage', {
                            storage: storage.name,
                        })
                    }}</Link
                >
            </Button>
        </template>
    </div>
</template>
