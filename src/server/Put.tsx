import { Button, Select, Switch } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useState } from 'react';
import { get, here, HOME, usePress, why, type FileRow, type Hole, type Task, type Template, type Version } from '../api';
import Files from '../Files';
import { Questions, Runs, Tasks } from '../Holds';
import { Ask, Fact, Field, Parts, Pending, Quiet, Tabs, Wrong } from '../parts';
import type { Page } from '../Server';
import { useWords } from '../words';

interface Check {
    version: Version;
    files: { new: number; over: number; bytes: number; written: string[]; early: boolean };
    blocked: string[];
    beside: string[];
    variables: { env: string; name: string; closed: boolean; from: string | null; to: string | null }[];
    image: string | null;
    command: boolean;
    tasks: Task[];
    may_tasks: boolean;
    questions: Hole[];
    random: number;
    ports: { needs: number; has: number };
    databases: { needs: number; free: number; can: boolean };
    game: { template: string | null; server: string | null; compare: number | null };
    running: boolean;
    contains: Record<string, number>;
    foreign: boolean;
    scanner: boolean;
    days: number;
}
type Step = 'does' | 'values' | 'overview';

/** A template onto this server. Shows what it would do before anything is done. */
export default function Put({ uuid, page, template, onClose }: { uuid: string; page: Page; template: Template; onClose: () => void }) {
    const { t, size, day, names } = useWords();
    const press = usePress();
    const [version, setVersion] = useState(template.newest?.id ?? 0);
    const one = useQuery({ queryKey: ['tplx', 'one', template.id], queryFn: () => get<{ versions: Version[] }>(`${HOME}/${template.id}`), enabled: template.versions > 1 });
    const { data, error, refetch } = useQuery({ queryKey: ['tplx', 'check', uuid, template.id, version], queryFn: async () => (await press<Check>(`${here(uuid)}/check`, { template: template.id, version })) as Check, staleTime: 60_000 });
    const files = useQuery({ queryKey: ['tplx', 'files', template.id, version], queryFn: async () => (await get<{ files: FileRow[] }>(`${HOME}/${template.id}/versions/${version}/files`)).files, enabled: !!data, staleTime: Infinity });
    const [step, setStep] = useState<Step>('does');
    const [wish, setWish] = useState({ files: true, start: page.can.set, tasks: page.can.plan, databases: true, aside: false, run: false });
    const [stop, setStop] = useState(true);
    const [given, setGiven] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState('');
    const set = (some: Partial<typeof wish>) => setWish({ ...wish, ...some });

    const hasFiles = !!data && data.files.new + data.files.over > 0;
    const databases = !!data && data.databases.needs > 0 && data.databases.can && data.databases.free >= data.databases.needs;
    const withStart = wish.start && page.can.set && !!data && data.variables.length + (data.image ? 1 : 0) > 0;
    const withTasks = wish.tasks && !!data?.may_tasks && !!data && data.tasks.length > 0;
    const questions = data?.questions ?? [];
    const steps: Step[] = questions.length > 0 ? ['does', 'values', 'overview'] : ['does', 'overview'];
    const place = steps.indexOf(step);
    const stopped = !data?.running || (stop && page.can.power);
    const save = async () => {
        if (!data) return;
        setBusy(true);
        setWrong('');
        try {
            await press(`${here(uuid)}/put`, {
                template: template.id,
                version: data.version.id,
                files: wish.files && hasFiles,
                start: withStart || (wish.start && page.can.set && (data.questions.length > 0 || data.random > 0)),
                tasks: withTasks,
                databases: wish.databases && databases,
                aside: wish.aside,
                stop: data.running && stop && page.can.power,
                run: wish.run && page.can.power,
                values: Object.fromEntries(questions.map((hole) => [hole.id, given[hole.id] ?? hole.default ?? ''])),
            });
            onClose();
        } catch (problem) {
            setWrong(why(problem));
            setBusy(false);
        }
    };
    const blocks = data ? [data.blocked.length > 0 && t('put.blocked', { names: names(data.blocked.slice(0, 5)) }), data.ports.has < data.ports.needs && t('put.ports', { count: data.ports.needs, has: data.ports.has })].filter((word): word is string => !!word) : [];

    return (
        <Ask
            wide
            title={t('put.title', { name: template.name })}
            busy={busy}
            onClose={onClose}
            footer={
                <>
                    {place === 0 ? <Button.Text onClick={onClose}>{t('cancel')}</Button.Text> : <Button.Text onClick={() => setStep(steps[place - 1]!)}>{t('back')}</Button.Text>}
                    {step === 'overview' ? (
                        <Button isLoading={busy} disabled={!data || blocks.length > 0 || !stopped || !((wish.files && hasFiles) || withStart || withTasks)} onClick={() => void save()}>
                            {t('server.put')}
                        </Button>
                    ) : (
                        <Button disabled={!data || blocks.length > 0} onClick={() => setStep(steps[place + 1]!)}>
                            {t('next')}
                        </Button>
                    )}
                </>
            }
        >
            <Tabs label={t('make.steps')} now={step} onChange={(next) => data && setStep(next)} all={steps.map((id) => ({ id, name: t(`put.${id}`) }))} />
            {!data ? (
                <Pending error={error} again={() => void refetch()} />
            ) : (
                <>
                    {step === 'does' && (
                        <>
                            {template.versions > 1 && (
                                <Field label={t('version')}>
                                    {(id) => <Select id={id} value={version} options={(one.data?.versions ?? [data.version]).map((each) => ({ value: each.id, label: `${t('card.version', { number: each.number, day: day(each.at) })}${each.note ? `: ${each.note}` : ''}` }))} onChange={(value) => setVersion(Number(value))} />}
                                </Field>
                            )}
                            {blocks.map((word) => (
                                <Wrong key={word}>{word}</Wrong>
                            ))}
                            {data.game.compare === 1 && <Wrong>{t('put.newer', { template: data.game.template ?? '', server: data.game.server ?? '' })}</Wrong>}
                            {data.game.compare === -1 && <Quiet>{t('put.older', { template: data.game.template ?? '', server: data.game.server ?? '' })}</Quiet>}
                            {data.foreign && (
                                <div className='tplx-box'>
                                    <p className='tplx-strong'>{template.foreign ? t('put.foreign') : t('put.other', { name: template.from ?? '' })}</p>
                                    <Runs contains={data.contains} />
                                    <Quiet>{t(data.scanner ? 'put.scan' : 'put.no_scan')}</Quiet>
                                </div>
                            )}
                            {hasFiles && (
                                <>
                                    <Switch checked={wish.files} onChange={(on) => set({ files: on })} label={t('put.files')} description={t(data.files.early ? 'put.files_early' : 'put.files_text', { count: data.files.new, over: data.files.over, size: size(data.files.bytes) })} controlPosition='end' />
                                    {files.data && (
                                        <details className='tplx-fold'>
                                            <summary>{t('put.see')}</summary>
                                            <Files files={files.data} />
                                        </details>
                                    )}
                                    {data.files.written.length > 0 && (
                                        <details className='tplx-fold'>
                                            <summary>{t('put.over', { count: data.files.over })}</summary>
                                            <ul className='tplx-paths'>
                                                {data.files.written.map((path) => (
                                                    <li key={path}>{path}</li>
                                                ))}
                                            </ul>
                                        </details>
                                    )}
                                    {data.beside.length > 0 && <Switch checked={wish.aside} onChange={(on) => set({ aside: on })} label={t('put.aside', { count: data.beside.length })} description={`${names(data.beside.slice(0, 6).map((path) => path.split('/').pop()!))}. ${t('put.aside_help')}`} controlPosition='end' />}
                                </>
                            )}
                            {(data.variables.length > 0 || data.image) &&
                                (page.can.set ? (
                                    <>
                                        <Switch checked={wish.start} onChange={(on) => set({ start: on })} label={t('make.start_on')} description={t('put.start_help')} controlPosition='end' />
                                        {wish.start && (
                                            <dl className='tplx-bill'>
                                                {data.variables.map((each) => (
                                                    <Fact key={each.env} name={each.name}>
                                                        {each.closed ? (
                                                            t('put.closed')
                                                        ) : each.to === null ? (
                                                            t('holds.own')
                                                        ) : (
                                                            <>
                                                                {each.from !== null && <span className='tplx-quiet'>{t('put.from', { value: each.from || t('empty') })} </span>}
                                                                <bdi className='tplx-strong'>{each.to || t('empty')}</bdi>
                                                            </>
                                                        )}
                                                    </Fact>
                                                ))}
                                                {data.image && (
                                                    <Fact name={t('image')}>
                                                        <bdi>{data.image}</bdi>
                                                    </Fact>
                                                )}
                                            </dl>
                                        )}
                                    </>
                                ) : (
                                    <Quiet>{t('put.no_start')}</Quiet>
                                ))}
                            {data.command && <Quiet>{t('put.command')}</Quiet>}
                            {data.tasks.length > 0 &&
                                (data.may_tasks ? (
                                    <>
                                        <Switch checked={wish.tasks} onChange={(on) => set({ tasks: on })} label={t('tasks')} description={t('put.tasks_help')} controlPosition='end' />
                                        {wish.tasks && <Tasks all={data.tasks} />}
                                    </>
                                ) : (
                                    <Quiet>{t('put.no_plan')}</Quiet>
                                ))}
                            {data.databases.needs > 0 && (databases ? <Switch checked={wish.databases} onChange={(on) => set({ databases: on })} label={t('put.databases', { count: data.databases.needs })} description={t('put.databases_help')} controlPosition='end' /> : <Quiet>{t('put.no_databases', { count: data.databases.needs })}</Quiet>)}
                        </>
                    )}
                    {step === 'values' && (
                        <>
                            <Quiet>{t('ask.text')}</Quiet>
                            <Questions all={questions} given={given} onChange={(id, value) => setGiven({ ...given, [id]: value })} />
                        </>
                    )}
                    {step === 'overview' && (
                        <>
                            <ul className='tplx-stack'>
                                {wish.files && hasFiles && <li>{t('put.files_text', { count: data.files.new, over: data.files.over, size: size(data.files.bytes) })}</li>}
                                {withStart && <li>{t('put.sum_start')}</li>}
                                {withTasks && <li>{t('put.sum_tasks', { count: data.tasks.length })}</li>}
                                {data.random > 0 && <li>{t('put.sum_random', { count: data.random })}</li>}
                            </ul>
                            <Quiet>{t('put.safe', { count: data.days })}</Quiet>
                            {data.running && (page.can.power ? <Switch checked={stop} onChange={setStop} label={t('put.stop')} description={t('put.stop_help')} controlPosition='end' /> : <Wrong>{t('put.stop_first')}</Wrong>)}
                            {!data.running && page.can.power && <Switch checked={wish.run} onChange={(on) => set({ run: on })} label={t('put.run')} controlPosition='end' />}
                            <Wrong>{wrong}</Wrong>
                        </>
                    )}
                    <Quiet>
                        <Parts all={[data.version.game, data.version.game_version]} />
                    </Quiet>
                </>
            )}
        </Ask>
    );
}
