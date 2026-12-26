import { Button, Checkbox, Dialog, Select, type SelectOption, Spinner, useNavigationBlocker } from '@pterodactyl/sdk';
import { Fragment, useId, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { why } from './api';
import { useWords } from './words';
import { mark } from './mark';

type Tone = 'good' | 'wait' | 'bad' | 'quiet';
export const Dot = ({ tone }: { tone: Tone }) => <span aria-hidden className='tplx-dot' data-tone={tone} />;
/** Parts of one line with commas between. Each keeps its own direction, so an English name in an Arabic line does not mix the others up. */
export function Parts({ all }: { all: (string | null | undefined)[] }) {
    const { comma } = useWords();
    return all.filter(Boolean).map((one, at) => (
        <Fragment key={at}>
            {at > 0 && comma}
            <bdi>{one}</bdi>
        </Fragment>
    ));
}
export const Quiet = ({ children, id }: { children: ReactNode; id?: string }) => (
    <p id={id} className='tplx-quiet'>
        {children}
    </p>
);
export const Wrong = ({ children }: { children: ReactNode }) =>
    children ? (
        <p role='alert' className='tplx-wrong'>
            {children}
        </p>
    ) : null;

/** Loading, or what went wrong with a way to try again. */
export function Pending({ error, again }: { error: unknown; again: () => void }) {
    const { t } = useWords();
    return error ? (
        <div role='alert' className='tplx-box tplx-line'>
            <p>{why(error)}</p>
            <Button onClick={again}>{t('again')}</Button>
        </div>
    ) : (
        <div className='tplx-wait'>
            <Spinner centered />
        </div>
    );
}

export function Empty({ title, children }: { title: string; children?: ReactNode }) {
    return (
        <div className='tplx-box tplx-empty'>
            <p className='tplx-strong'>{title}</p>
            {children}
        </div>
    );
}

/** A dialog that runs the way its words run. */
export function Ask({ title, onClose, busy, children, footer, wide, kept }: { title: string; onClose: () => void; busy?: boolean; children: ReactNode; footer: ReactNode; wide?: boolean; kept?: boolean }) {
    const { dir, t } = useWords();
    const typed = useRef(new Map<HTMLInputElement | HTMLTextAreaElement, string>());
    const [leaving, setLeaving] = useState<((yes: boolean) => void) | null>(null);
    // Escape, the sign above and the browser's way back do not throw away what somebody wrote. `kept`: it is remembered anyway.
    // `busy`: it is being sent, and going on to the next page is then the end of it, not a loss.
    const wrote = () => !kept && !busy && [...typed.current].some(([field, before]) => field.value !== before && field.value.trim() !== '');
    const question = () => new Promise<boolean>((answer) => setLeaving(() => answer));
    const decide = (yes: boolean) => {
        leaving?.(yes);
        setLeaving(null);
    };
    useNavigationBlocker(wrote, { message: t('leave'), confirm: question });
    const close = async () => {
        if (leaving) return decide(false);
        if (!wrote() || (await question())) onClose();
    };
    return (
        <Dialog
            open
            onClose={() => void close()}
            preventExternalClose={busy}
            title={
                <span dir={dir} className='tplx-title'>
                    {title}
                </span>
            }
        >
            <div
                dir={dir}
                ref={mark} className='tplx-ask'
                data-wide={wide || undefined}
                onInputCapture={({ target }) => {
                    if ((target instanceof HTMLTextAreaElement || (target instanceof HTMLInputElement && !['checkbox', 'radio', 'file'].includes(target.type))) && !typed.current.has(target)) {
                        typed.current.set(target, target.defaultValue);
                    }
                }}
            >
                {children}
            </div>
            <Dialog.Footer>
                {leaving ? (
                    <div dir={dir} className='tplx-leave' role='alert'>
                        <p>{t('leave')}</p>
                        <div className='tplx-buttons'>
                            <Button isSecondary onClick={() => decide(true)}>
                                {t('leave_yes')}
                            </Button>
                            <Button onClick={() => decide(false)}>{t('leave_no')}</Button>
                        </div>
                    </div>
                ) : (
                    footer
                )}
            </Dialog.Footer>
        </Dialog>
    );
}

/** A label, its field, and what is wrong with it or helps with it. */
export function Field({ label, help, error, children }: { label: string; help?: ReactNode; error?: string; children: (id: string) => ReactNode }) {
    const id = useId();
    return (
        <div className='tplx-field'>
            <label className='tplx-label' htmlFor={id}>
                {label}
            </label>
            {children(id)}
            {error ? <Wrong>{error}</Wrong> : help && <Quiet>{help}</Quiet>}
        </div>
    );
}

export function Tabs<T extends string>({ all, now, label, onChange }: { all: { id: T; name: string; count?: number }[]; now: T; label: string; onChange: (id: T) => void }) {
    const list = useRef<HTMLDivElement>(null);
    const keys = (event: KeyboardEvent, place: number) => {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
        const forward = event.key === (getComputedStyle(event.currentTarget).direction === 'rtl' ? 'ArrowLeft' : 'ArrowRight');
        const next = (place + (forward ? 1 : -1) + all.length) % all.length;
        onChange(all[next]!.id);
        list.current?.querySelectorAll<HTMLElement>('[role=tab]')[next]?.focus();
    };
    return (
        <div ref={list} role='tablist' aria-label={label} className='tplx-tabs'>
            {all.map((tab, place) => (
                <button key={tab.id} type='button' role='tab' id={`tplx-tab-${tab.id}`} aria-controls='tplx-panel' aria-selected={tab.id === now} tabIndex={tab.id === now ? 0 : -1} className='tplx-tab' onClick={() => onChange(tab.id)} onKeyDown={(event) => keys(event, place)}>
                    {tab.name}
                    {!!tab.count && <span className='tplx-count'>{tab.count}</span>}
                </button>
            ))}
        </div>
    );
}

/** One of several: the chosen one has the border of the theme's colour. */
export function Choices<T extends string | number>({ label, all, now, onChange, columns }: { label: string; all: { id: T; name: ReactNode; text?: ReactNode }[]; now: T | null; onChange: (id: T) => void; columns?: boolean }) {
    const name = useId();
    return (
        <fieldset className='tplx-field'>
            <legend className='tplx-label'>{label}</legend>
            <div className='tplx-choices' data-columns={columns || undefined}>
                {all.map((one) => (
                    <label key={one.id} className='tplx-choice' data-on={one.id === now || undefined}>
                        <input type='radio' className='tplx-hidden' name={name} checked={one.id === now} onChange={() => onChange(one.id)} />
                        <span className='tplx-strong'>{one.name}</span>
                        {one.text && <span className='tplx-quiet'>{one.text}</span>}
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

/** A choice whose name stands beside it already, or above its column. */
export function Pick({ label, value, options, onChange }: { label: string; value: string | number; options: SelectOption[]; onChange: (value: string | number) => void }) {
    const id = useId();
    return (
        <div>
            <label className='tplx-hidden' htmlFor={id}>
                {label}
            </label>
            <Select id={id} value={value} options={options} onChange={onChange} />
        </div>
    );
}

/** How far something is. */
export const Bar = ({ percent, label }: { percent: number; label: string }) => (
    <div role='progressbar' aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent} className='tplx-bar'>
        <span style={{ inlineSize: `${percent > 0 ? Math.max(2, percent) : 0}%` }} />
    </div>
);

export function MadeBy() {
    const { t } = useWords();
    return (
        <p className='tplx-quiet'>
            {t('made_by')}{' '}
            <a className='tplx-link' href='https://zrzur.com/' target='_blank' rel='noopener'>
                Zrzur
            </a>
        </p>
    );
}

/** One line of a summary: what it is about, and what is said about it. */
export const Fact = ({ name, children }: { name: string; children: ReactNode }) => (
    <div>
        <dt>{name}</dt>
        <dd>{children}</dd>
    </div>
);

export const Tick = ({ checked, onChange, disabled, children }: { checked: boolean; onChange: (on: boolean) => void; disabled?: boolean; children: ReactNode }) => (
    <label className='tplx-tick' data-off={disabled || undefined}>
        <Checkbox checked={checked} disabled={disabled} onChange={onChange} />
        <span>{children}</span>
    </label>
);
