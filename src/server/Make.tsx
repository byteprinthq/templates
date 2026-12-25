import { Button, http, Input, Select, Switch, TextArea } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { get, here, usePress, why, type FileRow, type Job, type Mode } from '../api';
import Files, { above, takes, type Choice } from '../Files';
import { Ask, Bar, Choices, Fact, Field, Parts, Pick, Quiet, Tabs, Tick, Wrong } from '../parts';
import type { Page } from '../Server';
import { useWords } from '../words';

interface Find {
    id: string;
    kind: 'secret' | 'field' | 'port' | 'database';
    key: string;
    sure: boolean;
    places: [string, number][];
    more: number;
    mode: Mode;
    value?: string;
}
interface Draft {
    job: Job;
    files: FileRow[];
    shut: [string, number | null, string][];
    finds: Find[];
    unread: string[];
    in: string[];
    never: string[];
    most: { files: number; bytes: number; room: number | null };
    start: { image: string; command: boolean; variables: { env: string; name: string; hidden: boolean; secret: boolean; port: boolean; value: string | null }[] } | null;
    tasks: { id: number; name: string; active: boolean; steps: number; when: string }[] | null;
    databases: number;
    game_version: string | null;
}
const steps = ['what', 'files', 'secrets', 'start', 'overview'] as const;
type Step = (typeof steps)[number];
const none: FileRow[] = [];

/** A template of this server, step by step. Nothing is made before the last button. */
export default function Make({ uuid, page, onClose }: { uuid: string; page: Page; onClose: () => void }) {
    const { t, size, names } = useWords();
    const press = usePress();
    const [look, setLook] = useState<number | null>(page.look);
    const [step, setStep] = useState<Step>('what');
    const [name, setName] = useState('');
    const [note, setNote] = useState('');
    const [change, setChange] = useState('');
    const fits = page.mine.filter((one) => one.fits);
    const [into, setInto] = useState<number | null>(null);
    const [choice, setChoice] = useState<Choice>({ kinds: {}, paths: {} });
    const [modes, setModes] = useState<Record<string, Mode>>({});
    const [start, setStart] = useState(page.can.start);
    const [tasks, setTasks] = useState<number[] | null>(null);
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState('');

    const { data, error } = useQuery({ queryKey: ['tplx', 'look', uuid, look], enabled: look !== null, queryFn: () => get<Draft | { job: Job }>(`${here(uuid)}/look/${look}`), refetchInterval: ({ state }) => (state.data?.job.status === 'running' ? 1500 : false), staleTime: Infinity });
    const draft = data && 'files' in data ? data : null;
    const job = data?.job;
    const begun = useRef(false);
    const begin = useCallback(async () => {
        setWrong('');
        try {
            setLook((await http.post<Job>(`${here(uuid)}/look`)).data.id);
        } catch (problem) {
            setWrong(why(problem));
        }
    }, [uuid]);
    useEffect(() => {
        if (page.look === null && !begun.current) {
            begun.current = true;
            void begin();
        }
    }, [begin, page.look]);
    const chosenTasks = tasks ?? draft?.tasks?.map((one) => one.id) ?? [];
    const on = useCallback((path: string, kind: string) => (draft ? takes(choice, path, kind, draft.in, draft.never) : false), [choice, draft]);
    const taken = useMemo(() => (draft?.files ?? none).filter(([path, , kind]) => on(path, kind)), [draft, on]);
    const bytes = taken.reduce((all, one) => all + one[1], 0);
    const sorts = useMemo(() => {
        const all: Record<string, { files: number; size: number; taken: number }> = {};
        for (const [path, much, kind] of draft?.files ?? none) {
            const one = (all[kind] ??= { files: 0, size: 0, taken: 0 });
            one.files++;
            one.size += much;
            if (on(path, kind)) one.taken++;
        }
        return all;
    }, [draft, on]);
    const set = useMemo(() => new Set(taken.map((one) => one[0])), [taken]);
    // Only what stands in files that go in, or in the start settings, is asked about.
    const finds = (draft?.finds ?? []).filter((one) => one.kind !== 'port' && one.kind !== 'database' && (one.more > 0 || one.places.some(([path]) => set.has(path))));
    const secrets = finds.filter((one) => one.kind === 'secret');
    const fields = finds.filter((one) => one.kind === 'field');
    const ports = (draft?.finds ?? []).filter((one) => one.kind === 'port');
    const modeOf = (one: Find): Mode => modes[one.id] ?? (one.kind === 'field' ? 'keep' : one.mode);

    const choose = (path: string, take: boolean) =>
        setChoice((now) => {
            // A word about a folder replaces all words below it.
            const paths = Object.fromEntries(Object.entries(now.paths).filter(([at]) => at !== path && !at.startsWith(`${path}/`)));
            return { ...now, paths: { ...paths, [path]: take } };
        });
    const kind = (id: string, take: boolean) =>
        setChoice((now) => {
            // Words about single files of this kind are over, words about folders stay.
            const single = new Set((draft?.files ?? none).filter((one) => one[2] === id).map((one) => one[0]));
            return { kinds: { ...now.kinds, [id]: take }, paths: Object.fromEntries(Object.entries(now.paths).filter(([at]) => !single.has(at))) };
        });
    const save = async () => {
        if (!draft) return;
        setBusy(true);
        setWrong('');
        try {
            const released = secrets.filter((one) => !one.sure && modes[one.id] === 'keep').map((one) => one.id);
            // Below a folder with the same answer a word is not needed.
            const paths = Object.fromEntries(Object.entries(choice.paths).filter(([path, take]) => choice.paths[above(path)] !== take));
            await press(`${here(uuid)}/make`, { look, template: into, name: into ? null : name.trim(), note: into ? null : note, version_note: into ? change : null, kinds: choice.kinds, paths, start: start && page.can.start, tasks: page.can.tasks ? chosenTasks : [], modes: Object.fromEntries(Object.entries(modes).filter(([, mode]) => mode !== 'keep')), released });
            onClose();
        } catch (problem) {
            setWrong(why(problem));
            setBusy(false);
        }
    };

    const place = steps.indexOf(step);
    const named = into !== null || name.trim() !== '';
    const over = !draft ? '' : taken.length > draft.most.files ? t('make.many', { most: draft.most.files }) : bytes > draft.most.bytes ? t('make.large', { size: size(draft.most.bytes) }) : '';
    const nothing = !!draft && taken.length === 0 && !start && chosenTasks.length === 0;
    const ready = !!draft && draft.job.status === 'waiting';
    const failed = job && (job.status === 'failed' || job.status === 'cancelled') ? job.note : error ? why(error) : '';
    const may = (next: Step) => next === 'what' || (named && ready);
    const kinds = [...(draft?.in ?? []), 'world', 'players', 'data', 'logs', 'again', 'archives'].filter((one) => sorts[one]);
    const waiting = !ready && !failed && !wrong;

    return (
        <Ask
            wide
            title={t('make.title')}
            busy={busy}
            onClose={onClose}
            footer={
                <>
                    {place === 0 ? <Button.Text onClick={onClose}>{t('cancel')}</Button.Text> : <Button.Text onClick={() => setStep(steps[place - 1]!)}>{t('back')}</Button.Text>}
                    {step === 'overview' ? (
                        <Button isLoading={busy} disabled={!ready || !named || over !== '' || nothing} onClick={() => void save()}>
                            {t('make.save')}
                        </Button>
                    ) : (
                        <Button disabled={!may(steps[place + 1]!)} onClick={() => setStep(steps[place + 1]!)}>
                            {t('next')}
                        </Button>
                    )}
                </>
            }
        >
            <Tabs label={t('make.steps')} now={step} onChange={(next) => may(next) && setStep(next)} all={steps.map((id) => ({ id, name: t(`make.${id}`) }))} />
            {waiting && (
                <div>
                    <Quiet>{t(job?.step === 'read' ? 'make.reading' : 'make.looking')}</Quiet>
                    <Bar percent={job?.percent ?? 0} label={t('make.looking')} />
                </div>
            )}
            {(failed || (wrong && look === null)) && (
                <div className='tplx-line'>
                    <Wrong>{failed || wrong}</Wrong>
                    <Button isSecondary onClick={() => void begin()}>
                        {t('again')}
                    </Button>
                </div>
            )}
            {step === 'what' && (
                <>
                    {fits.length > 0 && (
                        <Choices
                            columns
                            label={t('make.into')}
                            now={into === null ? 'new' : 'old'}
                            onChange={(id) => setInto(id === 'new' ? null : fits[0]!.id)}
                            all={[
                                { id: 'new', name: t('make.new'), text: t('make.new_text') },
                                { id: 'old', name: t('make.old'), text: t('make.old_text') },
                            ]}
                        />
                    )}
                    {into === null ? (
                        <>
                            <Field label={t('name')}>{(id) => <Input id={id} maxLength={80} autoComplete='off' value={name} onChange={(event) => setName(event.target.value)} />}</Field>
                            <Field label={t('make.note')} help={t('make.note_help')}>
                                {(id) => <TextArea id={id} rows={2} maxLength={500} value={note} onChange={(event) => setNote(event.target.value)} />}
                            </Field>
                        </>
                    ) : (
                        <>
                            <Field label={t('make.which')}>{(id) => <Select id={id} value={into} options={fits.map((one) => ({ value: one.id, label: one.name }))} onChange={(value) => setInto(Number(value))} />}</Field>
                            <Field label={t('make.change')}>{(id) => <Input id={id} maxLength={200} autoComplete='off' value={change} onChange={(event) => setChange(event.target.value)} />}</Field>
                        </>
                    )}
                    <Quiet>{t('make.promise')}</Quiet>
                </>
            )}
            {step === 'files' && draft && (
                <>
                    <Quiet>{t('make.files_text')}</Quiet>
                    <div>
                        {kinds.map((id) => (
                            <Tick key={id} checked={choice.kinds[id] ?? draft.in.includes(id)} onChange={(take) => kind(id, take)}>
                                {t(`kinds.${id}`)}
                                <span className='tplx-quiet tplx:block'>{t('files.folder', { count: sorts[id]!.files, size: size(sorts[id]!.size) })}</span>
                            </Tick>
                        ))}
                    </div>
                    {(choice.kinds.players || choice.kinds.data) && <Quiet>{t('make.people')}</Quiet>}
                    <Files files={draft.files} taken={on} never={draft.never} choose={choose} />
                    {draft.shut.length > 0 && <Quiet>{t('make.shut', { names: names(draft.shut.slice(0, 8).map(([path]) => path)), count: draft.shut.length })}</Quiet>}
                    {over ? <Wrong>{over}</Wrong> : <p className='tplx-strong'>{t('make.sum', { count: taken.length, size: size(bytes) })}</p>}
                </>
            )}
            {step === 'secrets' && draft && (
                <>
                    <Quiet>{t(secrets.length > 0 ? 'make.secrets_text' : 'make.secrets_none')}</Quiet>
                    {secrets.length > 0 && (
                        <div>
                            {secrets.map((one) => (
                                <div key={one.id} className='tplx-find'>
                                    <div>
                                        <bdi className='tplx-strong'>{one.key}</bdi>
                                        <Quiet>
                                            <Places all={one.places} more={one.more} />
                                        </Quiet>
                                    </div>
                                    <Pick label={one.key} value={modeOf(one)} options={(['ask', 'random', 'empty', ...(one.sure ? [] : ['keep'])] as Mode[]).map((value) => ({ value, label: t(`mode.${value}`) }))} onChange={(value) => setModes({ ...modes, [one.id]: value as Mode })} />
                                </div>
                            ))}
                        </div>
                    )}
                    {fields.length > 0 && (
                        <fieldset className='tplx-field'>
                            <legend className='tplx-label'>{t('make.fields')}</legend>
                            {fields.map((one) => (
                                <Tick key={one.id} checked={modeOf(one) === 'ask'} onChange={(ask) => setModes({ ...modes, [one.id]: ask ? 'ask' : 'keep' })}>
                                    <bdi>{one.key}</bdi>
                                    <span className='tplx-quiet tplx:block'>
                                        <bdi>{one.value}</bdi>
                                    </span>
                                </Tick>
                            ))}
                            <Quiet>{t('make.fields_help')}</Quiet>
                        </fieldset>
                    )}
                    {ports.length > 0 && <Quiet>{t('make.ports', { names: names(ports.map((one) => one.key)) })}</Quiet>}
                    {draft.databases > 0 && <Quiet>{t('make.databases')}</Quiet>}
                    {draft.unread.length > 0 && <Quiet>{t('make.unread', { names: names(draft.unread.slice(0, 5)), count: draft.unread.length })}</Quiet>}
                </>
            )}
            {step === 'start' && draft && (
                <>
                    {draft.start ? (
                        <>
                            <Switch checked={start} onChange={setStart} label={t('make.start_on')} description={t('make.start_help')} controlPosition='end' />
                            {start && (
                                <dl className='tplx-bill'>
                                    {draft.start.variables.map((one) => (
                                        <Fact key={one.env} name={one.name}>
                                            {one.hidden ? t('make.hidden') : one.secret ? t('make.secret') : one.port ? t('make.port') : one.value ? <bdi>{one.value}</bdi> : t('empty')}
                                        </Fact>
                                    ))}
                                </dl>
                            )}
                        </>
                    ) : (
                        <Quiet>{t('make.no_start')}</Quiet>
                    )}
                    {draft.tasks === null ? (
                        <Quiet>{t('make.no_tasks_right')}</Quiet>
                    ) : draft.tasks.length === 0 ? (
                        <Quiet>{t('make.no_tasks')}</Quiet>
                    ) : (
                        <fieldset className='tplx-field'>
                            <legend className='tplx-label'>{t('tasks')}</legend>
                            {draft.tasks.map((one) => (
                                <Tick key={one.id} checked={chosenTasks.includes(one.id)} onChange={(take) => setTasks(take ? [...chosenTasks, one.id] : chosenTasks.filter((id) => id !== one.id))}>
                                    <bdi>{one.name}</bdi>
                                    <span className='tplx-quiet tplx:block'>
                                        <Parts all={[one.when, t('make.task_steps', { count: one.steps }), one.active ? null : t('make.task_off')]} />
                                    </span>
                                </Tick>
                            ))}
                        </fieldset>
                    )}
                </>
            )}
            {step === 'overview' && draft && (
                <>
                    <dl className='tplx-bill'>
                        <Fact name={t('name')}>
                            <bdi>{into === null ? name : fits.find((one) => one.id === into)?.name}</bdi>
                        </Fact>
                        <Fact name={t('game')}>
                            <Parts all={[page.egg.name, draft.game_version]} />
                        </Fact>
                        <Fact name={t('make.files')}>{t('files.folder', { count: taken.length, size: size(bytes) })}</Fact>
                        <Fact name={t('make.goes_in')}>{names(kinds.filter((id) => sorts[id]!.taken > 0).map((id) => t(`kinds.${id}`))) || t('nothing')}</Fact>
                        <Fact name={t('make.stays_out')}>{names([...kinds.filter((id) => sorts[id]!.taken === 0), ...[...new Set([...Object.keys(sorts).filter((id) => draft.never.includes(id)), ...draft.shut.map((one) => one[2])])]].map((id) => t(`kinds.${id}`))) || t('nothing')}</Fact>
                        <Fact name={t('make.secrets')}>{t('make.secrets_count', { count: secrets.filter((one) => modeOf(one) !== 'keep').length })}</Fact>
                        <Fact name={t('make.start_on')}>{t(start && draft.start ? 'yes' : 'no')}</Fact>
                        <Fact name={t('tasks')}>{chosenTasks.length}</Fact>
                    </dl>
                    {draft.files.some((file) => file[2] === 'eula') && <Quiet>{t('make.eula_out')}</Quiet>}
                    <Quiet>{t('make.again')}</Quiet>
                    <Wrong>{over || (nothing ? t('make.nothing') : wrong)}</Wrong>
                </>
            )}
        </Ask>
    );
}

function Places({ all, more }: { all: [string, number][]; more: number }) {
    const { t } = useWords();
    return (
        <>
            <Parts all={all.slice(0, 3).map(([path, line]) => t('make.place', { path, line }))} />
            {all.length + more > 3 && ` ${t('make.places_more', { count: all.length + more - 3 })}`}
        </>
    );
}
