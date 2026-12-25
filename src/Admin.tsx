import { Button, PageContentBlock, PageHeading, Spinner, useNavigationBlocker, usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import Collection from './admin/Collection';
import Jobs from './admin/Jobs';
import New from './admin/New';
import Settings from './admin/Settings';
import { ADMIN, get, type Egg, type Template } from './api';
import { MadeBy, Pending, Tabs } from './parts';
import { useWords } from './words';

export interface Kept extends Template {
    plain: { name: string; note: string };
    words: Record<string, { name: string; text: string }>;
    owner: string | null;
    taken: number;
    ports: number;
}
export interface All {
    templates: Kept[];
    eggs: Egg[];
    running: number;
}
export const allQuery = { queryKey: ['tplx', 'admin'], queryFn: () => get<All>(`${ADMIN}/`) };
const tabs = ['collection', 'servers', 'settings'] as const;
type Tab = (typeof tabs)[number];

export default function Admin() {
    const { t, dir, silent } = useWords();
    const search = usePanelLocation().search as Record<string, unknown> | undefined;
    const go = usePanelNavigate();
    const { data, error, refetch } = useQuery(allQuery);
    const tab: Tab = tabs.find((one) => one === search?.tab) ?? 'collection';
    const [dirty, setDirty] = useState(false);
    const [making, setMaking] = useState<number | true | null>(null);
    useNavigationBlocker(dirty, { message: t('leave') });
    useEffect(() => setDirty(false), [tab]);
    const open = (next: Tab) => {
        if (next !== tab) void go({ extension: 'templates', screen: 'admin', ...(next === 'collection' ? {} : { search: { tab: next } }) });
    };
    if (silent) {
        return (
            <PageContentBlock title='Templates'>
                <Spinner size='large' centered />
            </PageContentBlock>
        );
    }
    return (
        <PageContentBlock title={t('title')}>
            <div dir={dir} className='tplx-page'>
                <PageHeading title={t('title')} description={t('admin.about')} actions={!!data?.templates.length && <Button onClick={() => setMaking(true)}>{t('admin.new')}</Button>} />
                <Tabs label={t('title')} now={tab} onChange={open} all={tabs.map((id) => ({ id, name: t(`admin.${id}`), count: id === 'servers' ? data?.running : undefined }))} />
                <div key={tab} role='tabpanel' id='tplx-panel' aria-labelledby={`tplx-tab-${tab}`} className='tplx-in'>
                    {tab === 'settings' ? <Settings dirty={dirty} onDirty={setDirty} /> : tab === 'servers' ? <Jobs /> : data ? <Collection data={data} onMake={setMaking} /> : <Pending error={error} again={() => void refetch()} />}
                </div>
                <MadeBy />
                {making !== null && data && <New all={data.templates} first={making === true ? null : making} onClose={() => setMaking(null)} onMade={() => (setMaking(null), void refetch(), open('servers'))} />}
            </div>
        </PageContentBlock>
    );
}
