import type { ReactNode } from 'react';
import type { Facts, Hole, Task } from './api';
import { Fact, Field, Parts, Quiet } from './parts';
import { Input } from '@pterodactyl/sdk';
import { useWords } from './words';

/** What a planned task says and does. */
export const Tasks = ({ all }: { all: Task[] }) => (
    <ul>
        {all.map((one, at) => (
            <li key={at}>
                <bdi className='tplx-strong'>{one.name}</bdi>
                <Quiet>
                    <bdi>{[one.minute, one.hour, one.day_of_month, one.month, one.day_of_week].join(' ')}</bdi>
                </Quiet>
                {one.tasks.map((step, place) => (
                    <Quiet key={place}>
                        <bdi>
                            {step.action}: {step.payload.replace(/\{\{tplx:[^}]*\}\}/g, '…')}
                        </bdi>
                    </Quiet>
                ))}
            </li>
        ))}
    </ul>
);

/** Programs in it, said in plain words before anything of them can run. */
export function Runs({ contains }: { contains: Record<string, number> }) {
    const { t } = useWords();
    const all = Object.entries(contains).filter(([, count]) => count > 0);
    return all.length === 0 ? (
        <Quiet>{t('runs.none')}</Quiet>
    ) : (
        <p>
            {t('runs.some')} <Parts all={all.map(([what, count]) => t(`runs.${what}`, { count }))} />
        </p>
    );
}

/** What a version holds beside its files. */
export function Holds({ facts, children }: { facts: Facts; children?: ReactNode }) {
    const { t, names, size } = useWords();
    const left = Object.entries(facts.left).filter(([, one]) => one.files > 0);
    const asked = facts.holes.filter((one) => one.mode === 'ask');
    const drawn = facts.holes.filter((one) => one.mode === 'random');
    return (
        <>
            <dl className='tplx-bill'>
                <Fact name={t('game')}>
                    <Parts all={[facts.egg, facts.game_version]} />
                </Fact>
                {children}
                {facts.limits && (
                    <Fact name={t('holds.limits')}>
                        <Parts all={[facts.limits.memory > 0 ? size(facts.limits.memory * 1048576) : null, facts.limits.disk > 0 ? t('holds.disk', { size: size(facts.limits.disk * 1048576) }) : null, facts.limits.cpu > 0 ? `${facts.limits.cpu}%` : null]} />
                    </Fact>
                )}
                {facts.ports > 1 && <Fact name={t('holds.ports')}>{facts.ports}</Fact>}
                {facts.databases > 0 && <Fact name={t('holds.databases')}>{facts.databases}</Fact>}
                {asked.length > 0 && <Fact name={t('holds.asked')}>{names([...new Set(asked.map((one) => one.key))])}</Fact>}
                {drawn.length > 0 && <Fact name={t('holds.drawn')}>{names([...new Set(drawn.map((one) => one.key))])}</Fact>}
                {left.length > 0 && <Fact name={t('make.stays_out')}>{names(left.map(([kind]) => t(`kinds.${kind}`)))}</Fact>}
                {facts.lost.length > 0 && (
                    <Fact name={t('holds.lost')}>
                        {names(facts.lost.slice(0, 6).map(([path]) => path))}
                        {facts.lost.length > 6 && ` (${facts.lost.length})`}
                    </Fact>
                )}
                {facts.kept_out.length > 0 && <Fact name={t('holds.kept_out')}>{names(facts.kept_out.slice(0, 6).map(([path]) => path))}</Fact>}
            </dl>
            {facts.start && (
                <details className='tplx-fold'>
                    <summary>{t('make.start_on')}</summary>
                    <dl className='tplx-bill'>
                        {facts.start.variables.map((one) => (
                            <Fact key={one.env} name={one.name || one.env}>
                                {one.value === undefined ? t('make.hidden') : /\{\{tplx:/.test(one.value) ? t('holds.own') : one.value === '' ? t('empty') : <bdi>{one.value}</bdi>}
                            </Fact>
                        ))}
                    </dl>
                </details>
            )}
            {facts.tasks.length > 0 && (
                <details className='tplx-fold'>
                    <summary>{t('tasks')}</summary>
                    <Tasks all={facts.tasks} />
                </details>
            )}
        </>
    );
}

export const isLong = (key: string) => /motd|description/i.test(key);

/** What only the new server knows: its passwords, its name. */
export function Questions({ all, given, onChange }: { all: Hole[]; given: Record<string, string>; onChange: (id: string, value: string) => void }) {
    const { t, names } = useWords();
    return (
        <>
            {all.map((one) => (
                <Field key={one.id} label={one.key} help={names(one.places.slice(0, 3)) || t('ask.start')}>
                    {(id) => <Input id={id} dir='auto' autoComplete='off' spellCheck={false} maxLength={2000} placeholder={one.kind === 'field' ? undefined : t('ask.none')} value={given[one.id] ?? one.default ?? ''} onChange={(event) => onChange(one.id, event.target.value)} />}
                </Field>
            ))}
        </>
    );
}
