import { Button, PageContentBlock, PageHeading, Spinner, useCurrentServerUuid } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { get, here, usePress, why, type Egg, type Job, type Template } from './api';
import Card from './Card';
import { Working } from './Job';
import { Ask, Empty, MadeBy, Pending, Quiet, Wrong } from './parts';
import Make from './server/Make';
import Put from './server/Put';
import { useWords } from './words';

export interface Now {
    job: (Job & { title: string | null; mine: boolean }) | null;
    look: number | null;
}
export interface Page extends Now {
    egg: Egg;
    templates: Template[];
    mine: { id: number; name: string; fits: boolean }[];
    can: Record<'make' | 'put' | 'start' | 'tasks' | 'set' | 'plan' | 'databases' | 'power', boolean>;
    house: boolean;
    room: number | null;
    kept: { id: number; template: string; at: number; until: number; half: boolean; databases: number; can: boolean; why: string | null } | null;
}

/** Templates of one server: make one, put one on, take it back. */
export default function Server() {
    const uuid = useCurrentServerUuid() ?? '';
    const { t, dir, silent, moment, day } = useWords();
    const client = useQueryClient();
    const press = usePress();
    const page = useQuery({ queryKey: ['tplx', 'server', uuid], enabled: uuid !== '', queryFn: () => get<Page>(`${here(uuid)}/`), refetchInterval: ({ state }) => (state.data?.job?.status === 'running' ? 2000 : false) });
    const { data } = page;
    const [card, setCard] = useState<'make' | 'back' | null>(null);
    const [chosen, setChosen] = useState<Template | null>(null);
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState('');
    const job = data?.job && data.job.kind !== 'look' ? data.job : null;
    const again = () => client.invalidateQueries({ queryKey: ['tplx'] });

    // When something ends, files, start settings and schedules of the panel's own pages may be others.
    const ran = useRef(false);
    useEffect(() => {
        if (ran.current && job?.status !== 'running') void client.invalidateQueries();
        ran.current = job?.status === 'running';
    }, [job?.status, client]);

    if (silent) {
        return (
            <PageContentBlock title='Templates'>
                <Spinner size='large' centered />
            </PageContentBlock>
        );
    }
    const running = data?.job?.status === 'running';
    const back = async () => {
        setBusy(true);
        setWrong('');
        try {
            await press(`${here(uuid)}/back`);
            setCard(null);
            await again();
        } catch (error) {
            setWrong(why(error));
        } finally {
            setBusy(false);
        }
    };
    return (
        <PageContentBlock title={t('title')}>
            <div dir={dir} className='tplx-page'>
                <PageHeading
                    title={t('title')}
                    description={t('server.about')}
                    actions={
                        data?.can.make && (
                            <Button disabled={running} onClick={() => setCard('make')}>
                                {t('server.make')}
                            </Button>
                        )
                    }
                />
                {!data ? (
                    <Pending error={page.error} again={() => void page.refetch()} />
                ) : (
                    <>
                        {job && <Working job={job} server={uuid} onChange={again} />}
                        {data.kept && !running && (
                            <div className='tplx-box tplx-line'>
                                <div>
                                    <p className='tplx-strong'>{t(data.kept.half ? 'kept.half' : 'kept.title', { name: data.kept.template })}</p>
                                    <Quiet>{t('kept.text', { time: moment(data.kept.at), day: day(data.kept.until) })}</Quiet>
                                    {data.kept.why && <Quiet>{data.kept.why}</Quiet>}
                                </div>
                                {data.kept.can && (
                                    <Button isSecondary onClick={() => setCard('back')}>
                                        {t('kept.back')}
                                    </Button>
                                )}
                            </div>
                        )}
                        {!data.house && <Quiet>{t('server.closed')}</Quiet>}
                        {data.templates.length === 0 ? (
                            <Empty title={t('server.empty')}>
                                <Quiet>{t('server.empty_text', { game: data.egg.name })}</Quiet>
                            </Empty>
                        ) : (
                            <>
                                <h2 className='tplx-strong'>{t('server.fit', { game: data.egg.name })}</h2>
                                <div className='tplx-cards'>
                                    {data.templates.map((one) => (
                                        <Card key={one.id} one={one}>
                                            {data.can.put && (
                                                <Button isSecondary disabled={running} onClick={() => setChosen(one)}>
                                                    {t('server.put')}
                                                </Button>
                                            )}
                                        </Card>
                                    ))}
                                </div>
                            </>
                        )}
                        <MadeBy />
                    </>
                )}
                {card === 'make' && data && <Make uuid={uuid} page={data} onClose={() => (setCard(null), void again())} />}
                {chosen && data && <Put uuid={uuid} page={data} template={chosen} onClose={() => (setChosen(null), void again())} />}
                {card === 'back' && data?.kept && (
                    <Ask
                        title={t('kept.title_back')}
                        busy={busy}
                        onClose={() => setCard(null)}
                        footer={
                            <>
                                <Button.Text disabled={busy} onClick={() => setCard(null)}>
                                    {t('cancel')}
                                </Button.Text>
                                <Button isLoading={busy} onClick={() => void back()}>
                                    {t('kept.back')}
                                </Button>
                            </>
                        }
                    >
                        <p>{t('kept.ask', { name: data.kept.template })}</p>
                        <Quiet>{t('kept.ask_new')}</Quiet>
                        {data.kept.databases > 0 && <Quiet>{t('kept.databases', { count: data.kept.databases })}</Quiet>}
                        <Wrong>{wrong}</Wrong>
                    </Ask>
                )}
            </div>
        </PageContentBlock>
    );
}
