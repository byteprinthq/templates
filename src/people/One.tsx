import { Button, http, Input, TextArea, usePanelNavigate } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { get, HOME, why, type Facts, type FileRow, type Template, type Version } from '../api';
import Files from '../Files';
import { Holds, Runs } from '../Holds';
import { Ask, Empty, Fact, Field, Parts, Pending, Quiet, Tabs, Tick, Wrong } from '../parts';
import type { Mine } from '../People';
import { useWords } from '../words';

interface Whole {
    template: Template;
    own: boolean;
    name: string;
    note: string;
    egg_names: string[];
    versions: Version[];
    facts: Facts | null;
    export: boolean;
}
type Step = 'about' | 'files' | 'versions' | 'share' | 'edit';

/** One template: what is in it, its versions, who may use it. */
export default function One({ id, mine, onClose }: { id: number; mine: Mine; onClose: () => void }) {
    const { t, names, size, moment } = useWords();
    const client = useQueryClient();
    const go = usePanelNavigate();
    const { data, error, refetch } = useQuery({ queryKey: ['tplx', 'one', id], queryFn: () => get<Whole>(`${HOME}/${id}`) });
    const newest = data?.versions[0];
    const files = useQuery({ queryKey: ['tplx', 'files', id, newest?.id], queryFn: async () => (await get<{ files: FileRow[] }>(`${HOME}/${id}/versions/${newest!.id}/files`)).files, enabled: !!newest, staleTime: Infinity });
    const [tab, setTab] = useState<Step>('about');
    const [sure, setSure] = useState<'all' | number | null>(null);
    const [busy, setBusy] = useState('');
    const [wrong, setWrong] = useState('');
    const act = async (what: string, work: () => Promise<unknown>) => {
        setBusy(what);
        setWrong('');
        try {
            await work();
            await client.invalidateQueries({ queryKey: ['tplx', 'one', id] });
            return true;
        } catch (problem) {
            setWrong(why(problem));
            return false;
        } finally {
            setBusy('');
        }
    };
    const remove = async () => {
        if (sure === 'all') {
            if (await act('delete', () => http.delete(`${HOME}/${id}`))) onClose();
        } else if (await act('delete', () => http.delete(`${HOME}/${id}/versions/${sure}`))) {
            setSure(null);
        }
    };
    const servers = mine.servers.filter((one) => data?.template.eggs.includes(one.egg));
    const tabs: Step[] = ['about', 'files', 'versions', ...(data?.own && mine.can.share ? (['share'] as const) : []), ...(data?.own ? (['edit'] as const) : [])];
    return (
        <Ask
            wide
            title={data?.template.name ?? t('title')}
            busy={busy !== ''}
            onClose={onClose}
            footer={
                sure !== null ? (
                    <>
                        <Button.Text onClick={() => setSure(null)}>{t('cancel')}</Button.Text>
                        <Button.Danger isLoading={busy === 'delete'} onClick={() => void remove()}>
                            {t('delete')}
                        </Button.Danger>
                    </>
                ) : (
                    <Button isSecondary onClick={onClose}>
                        {t('close')}
                    </Button>
                )
            }
        >
            {!data ? (
                <Pending error={error} again={() => void refetch()} />
            ) : sure !== null ? (
                <>
                    <p>{sure === 'all' ? t('one.sure', { name: data.template.name }) : t('one.sure_version', { number: data.versions.find((one) => one.id === sure)?.number ?? 0 })}</p>
                    <Quiet>{t('one.sure_text')}</Quiet>
                    <Wrong>{wrong}</Wrong>
                </>
            ) : (
                <>
                    <Tabs label={data.template.name} now={tab} onChange={(next) => (setTab(next), setWrong(''))} all={tabs.map((one) => ({ id: one, name: t(`one.${one}`) }))} />
                    {tab === 'about' && data.facts && (
                        <>
                            {data.template.text && <p>{data.template.text}</p>}
                            <Holds facts={data.facts}>
                                <Fact name={t('one.fits')}>{names(data.egg_names) || t('nothing')}</Fact>
                            </Holds>
                            <Runs contains={data.facts.contains} />
                            {servers.length > 0 && (
                                <div className='tplx-field'>
                                    <p className='tplx-label'>{t('one.servers')}</p>
                                    <div className='tplx-buttons'>
                                        {servers.slice(0, 12).map((one) => (
                                            <Button key={one.id} isSecondary onClick={() => void go({ extension: 'templates', screen: 'main', params: { id: one.id } } as never)}>
                                                <bdi>{one.name}</bdi>
                                            </Button>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </>
                    )}
                    {tab === 'files' && (files.data ? files.data.length > 0 ? <Files files={files.data} /> : <Empty title={t('card.no_files')} /> : <Pending error={files.error} again={() => void files.refetch()} />)}
                    {tab === 'versions' && (
                        <ul className='tplx-list'>
                            {data.versions.map((one) => (
                                <li key={one.id} className='tplx-row'>
                                    <div>
                                        <p className='tplx-strong'>{t('one.number', { number: one.number })}</p>
                                        {one.note && <p>{one.note}</p>}
                                        <Quiet>
                                            <Parts all={[moment(one.at), t('files.folder', { count: one.files, size: size(one.bytes) }), one.game_version]} />
                                        </Quiet>
                                    </div>
                                    <div className='tplx-buttons'>
                                        {data.export && (
                                            <a className='tplx-link' href={`${HOME}/${id}/versions/${one.id}/export`} download>
                                                {t('one.export')}
                                            </a>
                                        )}
                                        {data.own && data.versions.length > 1 && <Button.Text onClick={() => setSure(one.id)}>{t('delete')}</Button.Text>}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    {tab === 'versions' && data.export && <Quiet>{t('one.export_help')}</Quiet>}
                    {tab === 'share' && <Share id={id} />}
                    {tab === 'edit' && <Edit data={data} mine={mine} busy={busy} save={(body) => void act('save', () => http.put(`${HOME}/${id}`, body))} onDelete={() => setSure('all')} />}
                    <Wrong>{wrong}</Wrong>
                </>
            )}
        </Ask>
    );
}

function Edit({ data, mine, busy, save, onDelete }: { data: Whole; mine: Mine; busy: string; save: (body: { name: string; note: string; eggs: number[] }) => void; onDelete: () => void }) {
    const { t } = useWords();
    const [now, setNow] = useState({ name: data.name, note: data.note, eggs: data.template.eggs });
    const same = JSON.stringify(now) === JSON.stringify({ name: data.name, note: data.note, eggs: data.template.eggs });
    return (
        <>
            <Field label={t('name')}>{(id) => <Input id={id} maxLength={80} autoComplete='off' value={now.name} onChange={(event) => setNow({ ...now, name: event.target.value })} />}</Field>
            <Field label={t('make.note')}>{(id) => <TextArea id={id} rows={2} maxLength={500} value={now.note} onChange={(event) => setNow({ ...now, note: event.target.value })} />}</Field>
            <EggList eggs={mine.eggs} now={now.eggs} onChange={(eggs) => setNow({ ...now, eggs })} />
            <div className='tplx-line'>
                <Button isLoading={busy === 'save'} disabled={same || now.name.trim() === '' || now.eggs.length === 0} onClick={() => save(now)}>
                    {t('save')}
                </Button>
                <Button.Text onClick={onDelete}>{t('one.delete')}</Button.Text>
            </div>
        </>
    );
}

export function EggList({ eggs, now, onChange }: { eggs: { id: number; name: string }[]; now: number[]; onChange: (eggs: number[]) => void }) {
    const { t } = useWords();
    const [search, setSearch] = useState('');
    const shown = eggs.filter((one) => one.name.toLowerCase().includes(search.trim().toLowerCase()));
    return (
        <fieldset className='tplx-field'>
            <legend className='tplx-label'>{t('eggs')}</legend>
            {eggs.length > 8 && <Input type='search' aria-label={t('search')} placeholder={t('search')} value={search} onChange={(event) => setSearch(event.target.value)} />}
            <div className='tplx-scroll'>
                {shown.map((one) => (
                    <Tick key={one.id} checked={now.includes(one.id)} onChange={(on) => onChange(on ? [...now, one.id] : now.filter((each) => each !== one.id))}>
                        <bdi>{one.name}</bdi>
                    </Tick>
                ))}
            </div>
            <Quiet>{t('eggs_help')}</Quiet>
        </fieldset>
    );
}

function Share({ id }: { id: number }) {
    const { t } = useWords();
    const client = useQueryClient();
    const key = ['tplx', 'shares', id];
    const { data, error, refetch } = useQuery({ queryKey: key, queryFn: () => get<{ people: { id: number; address: string }[] }>(`${HOME}/${id}/people`) });
    const [address, setAddress] = useState('');
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState('');
    const act = async (work: () => Promise<{ data: unknown }>) => {
        setBusy(true);
        setWrong('');
        try {
            client.setQueryData(key, (await work()).data);
            return true;
        } catch (problem) {
            setWrong(why(problem));
            return false;
        } finally {
            setBusy(false);
        }
    };
    const add = async () => {
        if (await act(() => http.post(`${HOME}/${id}/people`, { address: address.trim() }))) setAddress('');
    };
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    return (
        <>
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    if (address.trim() !== '') void add();
                }}
            >
                <Field label={t('share.who')} help={t('share.help')}>
                    {(field) => (
                        <div className='tplx-buttons'>
                            <Input id={field} className='tplx:flex-1' dir='ltr' autoComplete='off' maxLength={191} value={address} onChange={(event) => setAddress(event.target.value)} />
                            <Button type='submit' isLoading={busy} disabled={address.trim() === ''}>
                                {t('share.add')}
                            </Button>
                        </div>
                    )}
                </Field>
            </form>
            <Wrong>{wrong}</Wrong>
            {data.people.length > 0 && (
                <ul className='tplx-list'>
                    {data.people.map((one) => (
                        <li key={one.id} className='tplx-row'>
                            <bdi>{one.address}</bdi>
                            <Button.Text disabled={busy} onClick={() => void act(() => http.delete(`${HOME}/${id}/people/${one.id}`))}>
                                {t('remove')}
                            </Button.Text>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}
