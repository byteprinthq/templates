import { Button, Input, NumberInput, Select, Switch } from '@pterodactyl/sdk';
import { useQueries, useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { ADMIN, get, usePress, why, type Egg, type Facts, type Hole, type Version } from '../api';
import type { Kept } from '../Admin';
import { Questions } from '../Holds';
import { Ask, Fact, Field, Pending, Pick, Quiet, Tabs, Wrong } from '../parts';
import { useWords } from '../words';

interface Choices {
    version: Version;
    facts: Facts;
    questions: Hole[];
    eggs: Egg[];
    nodes: { id: number; name: string; closed: boolean; free: number }[];
    most: number;
}
interface Person {
    id: number;
    name: string;
    email: string;
}
interface Row {
    name: string;
    port: number | null;
    values: Record<string, string>;
}
type Step = 'what' | 'where' | 'limits' | 'values' | 'overview';
const steps: Step[] = ['what', 'where', 'limits', 'values', 'overview'];
const usual = { memory: 1024, disk: 5120, cpu: 100, swap: 0, io: 500, databases: 0, backups: 0, ports: 1 };

/** What two servers must never have in common. */
const own = (hole: Hole) => hole.kind === 'secret' && !hole.side;

/** One new server or many out of a template. Asked of the panel before the first one is made. */
export default function New({ all, first, onClose, onMade }: { all: Kept[]; first: number | null; onClose: () => void; onMade: () => void }) {
    const { t, names } = useWords();
    const press = usePress();
    const [template, setTemplate] = useState<number>(first ?? all[0]!.id);
    const { data, error, refetch } = useQuery({ queryKey: ['tplx', 'new', template], queryFn: () => get<Choices>(`${ADMIN}/new`, { template }) });
    const [step, setStep] = useState<Step>('what');
    const [egg, setEgg] = useState<number | null>(null);
    const [count, setCount] = useState(1);
    const [owner, setOwner] = useState<Person | null>(null);
    const [node, setNode] = useState(0);
    const [limits, setLimits] = useState<typeof usual | null>(null);
    const [wish, setWish] = useState({ tasks: true, command: false, install: true, run: true });
    const [name, setName] = useState('');
    const [rows, setRows] = useState<Row[]>([]);
    const [shared, setShared] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState('');
    const [fine, setFine] = useState(false);
    const many = Math.max(1, Math.min(data?.most ?? 1, count));
    const facts = data?.facts;
    const size = { ...usual, ...facts?.limits, ports: Math.max(facts?.limits?.ports ?? 1, facts?.ports ?? 1), databases: Math.max(facts?.limits?.databases ?? 0, facts?.databases ?? 0), ...limits };
    const kind = egg ?? data?.eggs[0]?.id ?? null;
    const row = (at: number): Row => rows[at] ?? { name: '', port: null, values: {} };
    const nameOf = (at: number) => row(at).name.trim() || (many > 1 ? name.trim().includes('{n}') ? name.trim().replaceAll('{n}', String(at + 1)) : `${name.trim()} ${at + 1}` : name.trim());
    const change = (at: number, some: Partial<Row>) => setRows(Array.from({ length: Math.max(rows.length, at + 1) }, (_, place) => (place === at ? { ...row(place), ...some } : row(place))));
    const body = () => ({
        template,
        version: data!.version.id,
        egg: kind,
        limits: size,
        ...wish,
        servers: Array.from({ length: many }, (_, at) => ({ name: nameOf(at), owner: owner!.id, node: node || null, port: node ? row(at).port : null, values: Object.fromEntries(data!.questions.map((hole) => [hole.id, (row(at).values[hole.id] || undefined) ?? (many > 1 && own(hole) ? '' : shared[hole.id] ?? hole.default ?? '')])) })),
    });
    // What is secret is asked server by server as soon as there are many.
    const common = (data?.questions ?? []).filter((one) => many === 1 || !own(one));
    const place = steps.indexOf(step);
    const ready: Record<Step, boolean> = { what: !!data && kind !== null && name.trim() !== '', where: owner !== null, limits: true, values: true, overview: true };
    const may = (next: Step) => steps.slice(0, steps.indexOf(next)).every((one) => ready[one]);

    // The panel is asked whether it would make them when the summary opens.
    useEffect(() => {
        if (step !== 'overview') return setFine(false);
        let gone = false;
        setWrong('');
        press(`${ADMIN}/new/check`, body())
            .then(() => gone || setFine(true))
            .catch((problem) => gone || setWrong(why(problem)));
        return () => {
            gone = true;
        };
        // Nothing can change while the summary is open.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [step]);
    const save = async () => {
        setBusy(true);
        setWrong('');
        try {
            await press(`${ADMIN}/new`, body());
            onMade();
        } catch (problem) {
            setWrong(why(problem));
            setBusy(false);
        }
    };
    const limit = (what: keyof typeof usual, unit = '', least = 0) => <Field label={t(`limits.${what}`) + (unit && ` (${unit})`)}>{(id) => <NumberInput id={id} min={least} value={size[what]} onValueChange={(value) => setLimits({ ...size, [what]: value ?? least })} />}</Field>;
    const place_ = data?.nodes.find((one) => one.id === node);

    return (
        <Ask
            wide
            title={t('admin.new')}
            busy={busy}
            onClose={onClose}
            footer={
                <>
                    {place === 0 ? <Button.Text onClick={onClose}>{t('cancel')}</Button.Text> : <Button.Text onClick={() => setStep(steps[place - 1]!)}>{t('back')}</Button.Text>}
                    {step === 'overview' ? (
                        <Button isLoading={busy} disabled={!fine} onClick={() => void save()}>
                            {t('new.save', { count: many })}
                        </Button>
                    ) : (
                        <Button disabled={!ready[step]} onClick={() => setStep(steps[place + 1]!)}>
                            {t('next')}
                        </Button>
                    )}
                </>
            }
        >
            <Tabs label={t('make.steps')} now={step} onChange={(next) => may(next) && setStep(next)} all={steps.map((id) => ({ id, name: t(`new.${id}`) }))} />
            {step === 'what' && (
                <>
                    <Field label={t('new.template')}>
                        {(id) => (
                            <Select
                                id={id}
                                value={template}
                                options={all.map((one) => ({ value: one.id, label: one.name }))}
                                onChange={(value) => {
                                    setTemplate(Number(value));
                                    setEgg(null);
                                    setLimits(null);
                                    setShared({});
                                    setRows([]);
                                }}
                            />
                        )}
                    </Field>
                    {!data ? (
                        <Pending error={error} again={() => void refetch()} />
                    ) : data.eggs.length === 0 ? (
                        <Wrong>{t('new.no_egg')}</Wrong>
                    ) : (
                        <>
                            {data.eggs.length > 1 && <Field label={t('game')}>{(id) => <Select id={id} value={kind!} options={data.eggs.map((one) => ({ value: one.id, label: one.name }))} onChange={(value) => setEgg(Number(value))} />}</Field>}
                            <div className='tplx-fields'>
                                <Field label={t('new.name')} help={many > 1 ? t('new.name_help') : undefined}>
                                    {(id) => <Input id={id} maxLength={180} autoComplete='off' value={name} onChange={(event) => setName(event.target.value)} />}
                                </Field>
                                <Field label={t('new.count')}>{(id) => <NumberInput id={id} min={1} max={data.most} value={count} onValueChange={(value) => setCount(value ?? 1)} />}</Field>
                            </div>
                        </>
                    )}
                </>
            )}
            {step === 'where' && data && (
                <>
                    <Owner now={owner} onChange={setOwner} />
                    <Field label={t('new.node')} help={place_ ? t('new.free', { count: place_.free }) : t('new.any_help')}>
                        {(id) => (
                            <Select
                                id={id}
                                value={node}
                                options={[{ value: 0, label: t('new.any') }, ...data.nodes.map((one) => ({ value: one.id, label: one.closed ? t('new.node_closed', { name: one.name }) : one.name, disabled: one.closed }))]}
                                onChange={(value) => {
                                    setNode(Number(value));
                                    setRows(rows.map((one) => ({ ...one, port: null })));
                                }}
                            />
                        )}
                    </Field>
                </>
            )}
            {step === 'limits' && data && (
                <>
                    <Quiet>{t(facts?.limits ? 'new.limits_text' : 'new.limits_none')}</Quiet>
                    <div className='tplx-fields' data-three>
                        {limit('memory', 'MB')}
                        {limit('disk', 'MB')}
                        {limit('cpu', '%')}
                        {limit('ports', '', facts?.ports ?? 1)}
                        {limit('databases', '', facts?.databases ?? 0)}
                        {limit('backups')}
                    </div>
                    <Switch checked={wish.install} onChange={(install) => setWish({ ...wish, install })} label={t('new.install')} description={t('new.install_help')} controlPosition='end' />
                    {facts!.tasks.length > 0 && <Switch checked={wish.tasks} onChange={(tasks) => setWish({ ...wish, tasks })} label={t('tasks')} description={names(facts!.tasks.map((one) => one.name))} controlPosition='end' />}
                    {facts!.start?.command && (
                        <Switch
                            checked={wish.command}
                            onChange={(command) => setWish({ ...wish, command })}
                            label={t('new.command')}
                            description={facts!.start.command.replace(/\{\{tplx:[^}]*\}\}/g, '…')}
                            controlPosition='end'
                        />
                    )}
                    <Switch checked={wish.run} onChange={(run) => setWish({ ...wish, run })} label={t('new.run')} controlPosition='end' />
                </>
            )}
            {step === 'values' && data && (
                <>
                    {data.questions.length === 0 && <Quiet>{t('new.no_values')}</Quiet>}
                    {common.length > 0 && (
                        <>
                            <Quiet>{t(many > 1 ? 'new.values_all' : 'ask.text')}</Quiet>
                            <Questions all={common} given={shared} onChange={(id, value) => setShared({ ...shared, [id]: value })} />
                        </>
                    )}
                    {common.length < data.questions.length && <Quiet>{t('new.secrets_each')}</Quiet>}
                    <Rows many={many} node={node} questions={data.questions} row={row} nameOf={nameOf} shared={shared} change={change} />
                </>
            )}
            {step === 'overview' && data && (
                <>
                    <dl className='tplx-bill'>
                        <Fact name={t('new.servers')}>{names(Array.from({ length: Math.min(many, 6) }, (_, at) => nameOf(at))) + (many > 6 ? ` (${many})` : '')}</Fact>
                        <Fact name={t('new.owner')}>
                            <bdi>{owner?.name}</bdi>
                        </Fact>
                        <Fact name={t('new.node')}>{place_ ? <bdi>{place_.name}</bdi> : t('new.any')}</Fact>
                        <Fact name={t('make.files')}>{t('files.count', { count: data.version.files })}</Fact>
                        {facts!.holes.some((one) => one.mode === 'random') && <Fact name={t('holds.drawn')}>{names([...new Set(facts!.holes.filter((one) => one.mode === 'random').map((one) => one.key))])}</Fact>}
                    </dl>
                    <Quiet>{t('new.promise')}</Quiet>
                    {!fine && !wrong && <Quiet>{t('new.asking')}</Quiet>}
                    <Wrong>{wrong}</Wrong>
                </>
            )}
        </Ask>
    );
}

function Owner({ now, onChange }: { now: Person | null; onChange: (one: Person | null) => void }) {
    const { t } = useWords();
    const [word, setWord] = useState('');
    const [slow, setSlow] = useState('');
    useEffect(() => {
        const timer = setTimeout(() => setSlow(word.trim()), 250);
        return () => clearTimeout(timer);
    }, [word]);
    const { data } = useQuery({ queryKey: ['tplx', 'who', slow], enabled: now === null, queryFn: async () => (await get<{ people: Person[] }>(`${ADMIN}/people`, { word: slow })).people, placeholderData: (old) => old });
    if (now) {
        return (
            <div className='tplx-field'>
                <p className='tplx-label'>{t('new.owner')}</p>
                <div className='tplx-line'>
                    <span>
                        <bdi className='tplx-strong'>{now.name}</bdi> <bdi className='tplx-quiet'>{now.email}</bdi>
                    </span>
                    <Button.Text onClick={() => onChange(null)}>{t('change')}</Button.Text>
                </div>
            </div>
        );
    }
    return (
        <Field label={t('new.owner')}>
            {(id) => (
                <>
                    <Input id={id} type='search' autoComplete='off' placeholder={t('new.owner_search')} value={word} onChange={(event) => setWord(event.target.value)} />
                    <ul className='tplx-list tplx-scroll tplx:mt-2'>
                        {data?.map((one) => (
                            <li key={one.id}>
                                <button type='button' className='tplx-row' onClick={() => onChange(one)}>
                                    <span>
                                        <bdi className='tplx-strong'>{one.name}</bdi> <bdi className='tplx-quiet'>{one.email}</bdi>
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </Field>
    );
}

/** What each server has for itself. An empty field takes what stands above. */
function Rows({ many, node, questions, row, nameOf, shared, change }: { many: number; node: number; questions: Hole[]; row: (at: number) => Row; nameOf: (at: number) => string; shared: Record<string, string>; change: (at: number, some: Partial<Row>) => void }) {
    const { t } = useWords();
    const [ports] = useQueries({ queries: [{ queryKey: ['tplx', 'ports', node], enabled: node > 0, queryFn: async () => (await get<{ ports: { id: number; name: string }[] }>(`${ADMIN}/people`, { node })).ports }] });
    if (many === 1 && node === 0) return <Quiet>{t('new.port_any')}</Quiet>;
    const used = new Set(Array.from({ length: many }, (_, at) => row(at).port));
    const port = (at: number) => (
        <Pick
            label={t('new.port_of', { name: nameOf(at) })}
            value={row(at).port ?? 0}
            options={[{ value: 0, label: t('new.port_free') }, ...(ports.data ?? []).filter((one) => one.id === row(at).port || !used.has(one.id)).map((one) => ({ value: one.id, label: one.name }))]}
            onChange={(value) => change(at, { port: Number(value) || null })}
        />
    );
    if (many === 1) return <Field label={t('new.port')}>{() => port(0)}</Field>;
    return (
        <div className='tplx-table'>
            <table>
                <thead>
                    <tr>
                        <th scope='col'>#</th>
                        <th scope='col'>{t('name')}</th>
                        {node > 0 && <th scope='col'>{t('new.port')}</th>}
                        {questions.map((one) => (
                            <th key={one.id} scope='col'>
                                <bdi>{one.key}</bdi>
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {Array.from({ length: many }, (_, at) => (
                        <tr key={at}>
                            <td>{at + 1}</td>
                            <td>
                                <Input aria-label={t('new.name_of', { count: at + 1 })} maxLength={191} autoComplete='off' placeholder={nameOf(at)} value={row(at).name} onChange={(event) => change(at, { name: event.target.value })} />
                            </td>
                            {node > 0 && <td>{port(at)}</td>}
                            {questions.map((one) => (
                                <td key={one.id}>
                                    <Input aria-label={`${one.key}, ${nameOf(at)}`} dir='auto' maxLength={2000} autoComplete='off' placeholder={own(one) ? t('ask.none') : shared[one.id] || one.default || t('ask.none')} value={row(at).values[one.id] ?? ''} onChange={(event) => change(at, { values: { ...row(at).values, [one.id]: event.target.value } })} />
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
