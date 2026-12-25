import { Button, http } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { ADMIN, get, why, type Job } from '../api';
import { useTold } from '../Job';
import { Bar, Dot, Empty, Parts, Pending, Quiet, Tick, Wrong } from '../parts';
import { useWords } from '../words';

type Row = Job & { title: string; name: string; owner: string | null; batch: string; row: number; server: { id: string; address: string | null } | null };
const key = ['tplx', 'jobs'];

/** Servers that are being made out of templates, and those of the last days. */
export default function Jobs() {
    const { t } = useWords();
    const { data, error, refetch } = useQuery({ queryKey: key, queryFn: async () => (await get<{ jobs: Row[] }>(`${ADMIN}/jobs`)).jobs, refetchInterval: ({ state }) => (state.data?.some((one) => one.status === 'running') ? 2500 : false) });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    if (data.length === 0) {
        return (
            <Empty title={t('jobs.empty')}>
                <Quiet>{t('jobs.empty_text')}</Quiet>
            </Empty>
        );
    }
    return (
        <ul className='tplx-list'>
            {data.map((one) => (
                <One key={one.id} one={one} />
            ))}
        </ul>
    );
}

function One({ one }: { one: Row }) {
    const { t, moment } = useWords();
    const client = useQueryClient();
    const told = useTold()(one);
    const [busy, setBusy] = useState('');
    const [wrong, setWrong] = useState('');
    const [away, setAway] = useState(false);
    const [server, setServer] = useState(false);
    const act = async (what: string, work: () => Promise<{ data: { jobs: Row[] } }>) => {
        setBusy(what);
        setWrong('');
        try {
            client.setQueryData(key, (await work()).data.jobs);
        } catch (problem) {
            setWrong(why(problem));
        } finally {
            setBusy('');
        }
    };
    const running = one.status === 'running';
    return (
        <li className='tplx-row'>
            <div className='tplx-stack'>
                <span className='tplx-state'>
                    <Dot tone={running ? 'wait' : one.status === 'done' ? 'good' : 'bad'} />
                    <span>
                        {one.server ? (
                            <a className='tplx-link tplx-strong' href={`/server/${one.server.id}`}>
                                <bdi>{one.name}</bdi>
                            </a>
                        ) : (
                            <bdi className='tplx-strong'>{one.name}</bdi>
                        )}
                        <span className='tplx-quiet tplx:block'>
                            <Parts all={[t('jobs.from', { name: one.title }), one.owner, one.server?.address, moment(one.at)]} />
                        </span>
                        <span className='tplx-quiet tplx:block'>{running ? t(`steps.${one.step}`) : one.status === 'done' ? t('job.done') : one.note}</span>
                        {!running && told.map((word) => <Quiet key={word}>{word}</Quiet>)}
                    </span>
                </span>
                {running && <Bar percent={one.percent} label={one.name} />}
                {away && one.server && (
                    <Tick checked={server} onChange={setServer}>
                        {t('jobs.with_server')}
                    </Tick>
                )}
                <Wrong>{wrong}</Wrong>
            </div>
            {one.status === 'failed' && (
                <div className='tplx-buttons'>
                    {away ? (
                        <>
                            <Button.Text onClick={() => setAway(false)}>{t('cancel')}</Button.Text>
                            <Button.Danger isLoading={busy === 'away'} onClick={() => void act('away', () => http.delete(`${ADMIN}/jobs/${one.id}`, { data: { server } }))}>
                                {t('remove')}
                            </Button.Danger>
                        </>
                    ) : (
                        <>
                            <Button.Text onClick={() => setAway(true)}>{t('remove')}</Button.Text>
                            <Button isSecondary isLoading={busy === 'again'} onClick={() => void act('again', () => http.post(`${ADMIN}/jobs/${one.id}/again`))}>
                                {t('again')}
                            </Button>
                        </>
                    )}
                </div>
            )}
        </li>
    );
}
