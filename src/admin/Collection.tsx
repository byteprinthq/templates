import { Button, http, Input, Select, Switch, TextArea } from '@pterodactyl/sdk';
import { useQueryClient } from '@tanstack/react-query';
import { useRef, useState } from 'react';
import { ADMIN, HOME, why, type Template } from '../api';
import { allQuery, type All, type Kept } from '../Admin';
import Card from '../Card';
import { Ask, Empty, Field, Quiet, Tabs, Wrong } from '../parts';
import { EggList } from '../people/One';
import { useWords } from '../words';

const languages: [string, string][] = [
    ['en', 'English'],
    ['ar', 'العربية'],
    ['de', 'Deutsch'],
    ['fr', 'Français'],
    ['es', 'Español'],
    ['ru', 'Русский'],
    ['zh', '简体中文'],
];

/** Every template of the panel. Those for everybody come first. */
export default function Collection({ data, onMake }: { data: All; onMake: (id: number) => void }) {
    const { t, size } = useWords();
    const [chosen, setChosen] = useState<number | null>(null);
    const [search, setSearch] = useState('');
    const word = search.trim().toLowerCase();
    const shown = data.templates.filter((one) => `${one.name} ${one.plain.name} ${one.owner ?? ''} ${one.newest?.game ?? ''}`.toLowerCase().includes(word));
    const now = data.templates.find((one) => one.id === chosen);
    if (data.templates.length === 0) {
        return (
            <Empty title={t('admin.empty')}>
                <Quiet>{t('people.how')}</Quiet>
            </Empty>
        );
    }
    return (
        <>
            {data.templates.length > 6 && <Input type='search' aria-label={t('search')} placeholder={t('search')} value={search} onChange={(event) => setSearch(event.target.value)} />}
            {shown.length === 0 && <Empty title={t('admin.none')} />}
            <div className='tplx-cards'>
                {shown.map((one) => (
                    <Card key={one.id} one={{ ...one, from: one.owner } as Template} onOpen={() => setChosen(one.id)}>
                        <Quiet>{t('admin.taken', { size: size(one.taken) })}</Quiet>
                        <div className='tplx-buttons'>
                            <Button isSecondary onClick={() => setChosen(one.id)}>
                                {t('change')}
                            </Button>
                            <Button isSecondary onClick={() => onMake(one.id)}>
                                {t('admin.new')}
                            </Button>
                        </div>
                    </Card>
                ))}
            </div>
            {now && <Edit key={now.id} one={now} data={data} onClose={() => setChosen(null)} />}
        </>
    );
}

type Step = 'about' | 'words' | 'eggs';

function Edit({ one, data, onClose }: { one: Kept; data: All; onClose: () => void }) {
    const { t } = useWords();
    const client = useQueryClient();
    const [now, setNow] = useState({ all: one.all, name: one.plain.name, note: one.plain.note, words: one.words, eggs: one.eggs });
    const [step, setStep] = useState<Step>('about');
    const [language, setLanguage] = useState('en');
    const [busy, setBusy] = useState('');
    const [wrong, setWrong] = useState('');
    const [sure, setSure] = useState(false);
    const file = useRef<HTMLInputElement>(null);
    const set = (some: Partial<typeof now>) => setNow({ ...now, ...some });
    const act = async (what: string, work: () => Promise<{ data: unknown }>, then?: () => void) => {
        setBusy(what);
        setWrong('');
        try {
            const { data: answer } = await work();
            if (what !== 'delete') client.setQueryData(allQuery.queryKey, answer);
            else await client.invalidateQueries({ queryKey: ['tplx'] });
            then?.();
        } catch (problem) {
            setWrong(why(problem));
        } finally {
            setBusy('');
        }
    };
    const said = now.words[language] ?? { name: '', text: '' };
    const say = (some: Partial<typeof said>) => set({ words: { ...now.words, [language]: { ...said, ...some } } });
    return (
        <Ask
            wide
            title={one.name}
            busy={busy !== ''}
            onClose={onClose}
            footer={
                sure ? (
                    <>
                        <Button.Text onClick={() => setSure(false)}>{t('cancel')}</Button.Text>
                        <Button.Danger isLoading={busy === 'delete'} onClick={() => void act('delete', () => http.delete(`${HOME}/${one.id}`), onClose)}>
                            {t('delete')}
                        </Button.Danger>
                    </>
                ) : (
                    <>
                        <Button.Text onClick={() => setSure(true)}>{t('one.delete')}</Button.Text>
                        <Button isLoading={busy === 'save'} disabled={now.name.trim() === '' || now.eggs.length === 0} onClick={() => void act('save', () => http.put(`${ADMIN}/${one.id}`, now), onClose)}>
                            {t('save')}
                        </Button>
                    </>
                )
            }
        >
            {sure ? (
                <>
                    <p>{t('one.sure', { name: one.name })}</p>
                    <Quiet>{t('one.sure_text')}</Quiet>
                </>
            ) : (
                <>
                    <Tabs label={one.name} now={step} onChange={setStep} all={(['about', 'words', 'eggs'] as const).map((id) => ({ id, name: t(`edit.${id}`) }))} />
                    {step === 'about' && (
                        <>
                            <Switch checked={now.all} onChange={(all) => set({ all })} label={t('edit.all')} description={t('edit.all_help')} controlPosition='end' />
                            <Field label={t('name')}>{(id) => <Input id={id} maxLength={80} autoComplete='off' value={now.name} onChange={(event) => set({ name: event.target.value })} />}</Field>
                            <Field label={t('make.note')}>{(id) => <TextArea id={id} rows={2} maxLength={500} value={now.note} onChange={(event) => set({ note: event.target.value })} />}</Field>
                            <Field label={t('edit.picture')} help={t('edit.picture_help')}>
                                {(id) => (
                                    <div className='tplx-buttons'>
                                        {one.picture && <img src={one.picture} alt='' className='tplx-thumb' />}
                                        <input
                                            ref={file}
                                            id={id}
                                            type='file'
                                            accept='image/png,image/jpeg,image/webp'
                                            className='tplx-hidden'
                                            tabIndex={-1}
                                            onChange={(event) => {
                                                const picked = event.target.files?.[0];
                                                event.target.value = '';
                                                if (!picked) return;
                                                const body = new FormData();
                                                body.append('file', picked);
                                                void act('picture', () => http.post(`${ADMIN}/${one.id}/picture`, body));
                                            }}
                                        />
                                        <Button isSecondary isLoading={busy === 'picture'} onClick={() => file.current?.click()}>
                                            {t('edit.choose')}
                                        </Button>
                                        {one.picture && <Button.Text onClick={() => void act('unpicture', () => http.delete(`${ADMIN}/${one.id}/picture`))}>{t('remove')}</Button.Text>}
                                    </div>
                                )}
                            </Field>
                        </>
                    )}
                    {step === 'words' && (
                        <>
                            <Quiet>{t('edit.words_help')}</Quiet>
                            <Field label={t('edit.language')}>{(id) => <Select id={id} value={language} options={languages.map(([value, label]) => ({ value, label }))} onChange={(value) => setLanguage(String(value))} />}</Field>
                            <Field label={t('name')}>{(id) => <Input id={id} dir={language === 'ar' ? 'rtl' : 'ltr'} maxLength={80} autoComplete='off' placeholder={now.name} value={said.name} onChange={(event) => say({ name: event.target.value })} />}</Field>
                            <Field label={t('make.note')}>{(id) => <TextArea id={id} dir={language === 'ar' ? 'rtl' : 'ltr'} rows={3} maxLength={500} placeholder={now.note} value={said.text} onChange={(event) => say({ text: event.target.value })} />}</Field>
                        </>
                    )}
                    {step === 'eggs' && <EggList eggs={data.eggs} now={now.eggs} onChange={(eggs) => set({ eggs })} />}
                </>
            )}
            <Wrong>{wrong}</Wrong>
        </Ask>
    );
}
