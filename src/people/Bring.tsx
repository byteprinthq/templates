import { Button, http, Input } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useRef, useState } from 'react';
import { get, HOME, send, why, type Facts, type FileRow, type Job, type Version } from '../api';
import Files from '../Files';
import { Holds, Runs } from '../Holds';
import { Ask, Bar, Field, Pending, Quiet, Wrong } from '../parts';
import type { Mine } from '../People';
import { useWords } from '../words';
import { EggList } from './One';

interface Brought {
    job: Job;
    name: string;
    note: string;
    eggs: number[];
    version: Version;
    facts: Facts;
    files: FileRow[];
    programs: string[];
}

/** A template from a file: sent, checked, read by a person, then taken or thrown away. */
export default function Bring({ mine, onClose }: { mine: Mine; onClose: () => void }) {
    const { t, size } = useWords();
    const [id, setId] = useState<number | null>(mine.bring);
    const [percent, setPercent] = useState<number | null>(null);
    const [wrong, setWrong] = useState('');
    const [busy, setBusy] = useState(false);
    const [now, setNow] = useState<{ name: string; eggs: number[] } | null>(null);
    const file = useRef<HTMLInputElement>(null);
    const gone = useRef(false);
    useEffect(() => {
        gone.current = false;
        return () => {
            gone.current = true;
        };
    }, []);
    const { data, error, refetch } = useQuery({ queryKey: ['tplx', 'bring', id], enabled: id !== null, queryFn: () => get<Brought | { job: Job }>(`${HOME}/bring/${id}`), refetchInterval: ({ state }) => (state.data?.job.status === 'running' ? 1500 : false), staleTime: Infinity });
    const all = data && 'files' in data ? data : null;
    const failed = data?.job.status === 'failed' || data?.job.status === 'cancelled';
    const wish = now ?? { name: all?.name ?? '', eggs: all?.eggs ?? [] };

    const pick = async (picked: File) => {
        setWrong('');
        if (picked.size > mine.largest) return setWrong(t('make.large', { size: size(mine.largest) }));
        setPercent(0);
        try {
            const next = await send(picked, setPercent, () => gone.current);
            if (!gone.current) setId(next);
        } catch (problem) {
            setWrong(why(problem));
        } finally {
            setPercent(null);
        }
    };
    const end = async (work: () => Promise<unknown>, then: () => void) => {
        setBusy(true);
        setWrong('');
        try {
            await work();
            then();
        } catch (problem) {
            setWrong(why(problem));
        } finally {
            setBusy(false);
        }
    };
    const away = () =>
        end(
            () => http.delete(`${HOME}/bring/${id}`),
            () => {
                setId(null);
                setNow(null);
            }
        );
    return (
        <Ask
            wide
            title={t('bring.title')}
            busy={busy || percent !== null}
            kept
            onClose={onClose}
            footer={
                all ? (
                    <>
                        <Button.Text disabled={busy} onClick={() => void away()}>
                            {t('bring.refuse')}
                        </Button.Text>
                        <Button isLoading={busy} disabled={wish.name.trim() === '' || wish.eggs.length === 0} onClick={() => void end(() => http.post(`${HOME}/bring/${id}`, wish), onClose)}>
                            {t('bring.accept')}
                        </Button>
                    </>
                ) : (
                    <Button.Text onClick={() => (percent !== null ? ((gone.current = true), onClose()) : onClose())}>{t('cancel')}</Button.Text>
                )
            }
        >
            {percent !== null ? (
                <>
                    <Quiet>{t('bring.sending')}</Quiet>
                    <Bar percent={percent} label={t('bring.sending')} />
                </>
            ) : id === null || failed ? (
                <>
                    <Quiet>{t('bring.text', { size: size(mine.largest) })}</Quiet>
                    {failed && <Wrong>{data?.job.note}</Wrong>}
                    <input
                        ref={file}
                        type='file'
                        accept='.gz,application/gzip'
                        className='tplx-hidden'
                        tabIndex={-1}
                        aria-label={t('bring.choose')}
                        onChange={(event) => {
                            const picked = event.target.files?.[0];
                            event.target.value = '';
                            if (picked) void pick(picked);
                        }}
                    />
                    <Button onClick={() => file.current?.click()}>{t('bring.choose')}</Button>
                </>
            ) : !data ? (
                <Pending error={error} again={() => void refetch()} />
            ) : !all ? (
                <>
                    <Quiet>{t('bring.checking')}</Quiet>
                    <Bar percent={data.job.percent} label={t('bring.checking')} />
                </>
            ) : (
                <>
                    <p>{t('bring.read')}</p>
                    <Runs contains={all.facts.contains} />
                    {all.programs.length > 0 && (
                        <details className='tplx-fold'>
                            <summary>{t('bring.programs', { count: all.programs.length })}</summary>
                            <ul className='tplx-paths'>
                                {all.programs.map((path) => (
                                    <li key={path}>{path}</li>
                                ))}
                            </ul>
                        </details>
                    )}
                    <Field label={t('name')}>{(field) => <Input id={field} maxLength={80} autoComplete='off' value={wish.name} onChange={(event) => setNow({ ...wish, name: event.target.value })} />}</Field>
                    {all.note && <Quiet>{all.note}</Quiet>}
                    <Holds facts={all.facts} />
                    {all.eggs.length === 0 && <Wrong>{t('bring.no_egg', { name: all.facts.egg })}</Wrong>}
                    <EggList eggs={mine.eggs} now={wish.eggs} onChange={(eggs) => setNow({ ...wish, eggs })} />
                    <details className='tplx-fold'>
                        <summary>{t('files.folder', { count: all.files.length, size: size(all.version.bytes) })}</summary>
                        <Files files={all.files} />
                    </details>
                </>
            )}
            <Wrong>{wrong}</Wrong>
        </Ask>
    );
}
