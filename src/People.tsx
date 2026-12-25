import { Button, PageContentBlock, PageHeading, Spinner, usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { get, HOME, type Egg, type Template } from './api';
import Card from './Card';
import { Bar, Empty, MadeBy, Pending, Quiet, Tabs } from './parts';
import Bring from './people/Bring';
import One from './people/One';
import { useWords } from './words';

export interface Mine {
    templates: Template[];
    taken: number;
    space: number;
    count: number;
    can: { make: boolean; share: boolean; export: boolean; bring: boolean };
    largest: number;
    bring: number | null;
    eggs: Egg[];
    servers: { id: string; name: string; egg: number }[];
}
const tabs = ['mine', 'shared', 'panel'] as const;
type Tab = (typeof tabs)[number];

/** Everything a person can use: their own templates, those shared with them, and those for everybody. */
export default function People() {
    const { t, dir, silent, size } = useWords();
    const search = usePanelLocation().search as Record<string, unknown> | undefined;
    const go = usePanelNavigate();
    const client = useQueryClient();
    const { data, error, refetch } = useQuery({ queryKey: ['tplx', 'people'], queryFn: () => get<Mine>(`${HOME}/`) });
    const [bring, setBring] = useState(false);
    const [chosen, setChosen] = useState<number | null>(null);
    const tab: Tab = tabs.find((one) => one === search?.tab) ?? 'mine';
    const open = (next: Tab) => void go({ extension: 'templates', screen: 'people', ...(next === 'mine' ? {} : { search: { tab: next } }) });
    const again = () => client.invalidateQueries({ queryKey: ['tplx'] });

    if (silent) {
        return (
            <PageContentBlock title='Templates'>
                <Spinner size='large' centered />
            </PageContentBlock>
        );
    }
    const sorted = { mine: [], shared: [], panel: [] } as Record<Tab, Template[]>;
    for (const one of data?.templates ?? []) sorted[one.mine ? 'mine' : one.all ? 'panel' : 'shared'].push(one);
    return (
        <PageContentBlock title={t('title')}>
            <div dir={dir} className='tplx-page'>
                <PageHeading
                    title={t('title')}
                    description={t('people.about')}
                    actions={
                        data?.can.bring && (
                            <Button isSecondary onClick={() => setBring(true)}>
                                {t(data.bring ? 'bring.waits' : 'bring.button')}
                            </Button>
                        )
                    }
                />
                {!data ? (
                    <Pending error={error} again={() => void refetch()} />
                ) : (
                    <>
                        <Tabs label={t('title')} now={tab} onChange={open} all={tabs.map((id) => ({ id, name: t(`people.${id}`), count: sorted[id].length }))} />
                        <div key={tab} role='tabpanel' id='tplx-panel' aria-labelledby={`tplx-tab-${tab}`} className='tplx-in'>
                            {sorted[tab].length === 0 ? (
                                <Empty title={t(`people.no_${tab}`)}>{tab === 'mine' && <Quiet>{t('people.how')}</Quiet>}</Empty>
                            ) : (
                                <div className='tplx-cards'>
                                    {sorted[tab].map((one) => (
                                        <Card key={one.id} one={one} onOpen={() => setChosen(one.id)}>
                                            <Button isSecondary onClick={() => setChosen(one.id)}>
                                                {t('open')}
                                            </Button>
                                        </Card>
                                    ))}
                                </div>
                            )}
                            {tab === 'mine' && data.space > 0 && (
                                <div>
                                    <Quiet>{t('people.space', { taken: size(data.taken), space: size(data.space) })}</Quiet>
                                    <Bar percent={Math.min(100, Math.round((data.taken / data.space) * 100))} label={t('people.space', { taken: size(data.taken), space: size(data.space) })} />
                                </div>
                            )}
                        </div>
                        <MadeBy />
                    </>
                )}
                {bring && data && <Bring mine={data} onClose={() => (setBring(false), void again())} />}
                {chosen !== null && data && <One id={chosen} mine={data} onClose={() => (setChosen(null), void again())} />}
            </div>
        </PageContentBlock>
    );
}
