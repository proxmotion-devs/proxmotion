import { index, scripts } from '@/routes/admin/os-templates';
import { edit } from '@/routes/admin/apps';
import { create } from '@/routes/admin/servers';
export const catalogLinks = {
    templates: (section?: string) =>
        index({ query: { section: section === 'vm' ? undefined : section } }),
    scripts: (uuid: string) => scripts(uuid),
    recipe: (slug: string) => edit(slug),
    createServer: (uuid: string) => create({ query: { os_template: uuid } }),
};
export const loadCodeEditor = () => import('@/lib/monaco');
