import { Button, http, Input, NumberInput, Switch, toast } from '@pterodactyl/sdk';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { ADMIN, get, why } from '../api';
import { Choices, Fact, Field, Pending, Quiet, Wrong } from '../parts';
import { useWords } from '../words';

interface Options {
    make: boolean;
    share: boolean;
    export: boolean;
    bring: boolean;
    space_mb: number;
    count: number;
    largest_mb: number;
    files: number;
    days: number;
    store: 'panel' | 's3';
    folder: string;
    s3: { address: string; bucket: string; region: string; key: string; in_path: boolean };
}
interface All {
    options: Options;
    usual: string;
    secret: boolean;
    free: number | null;
    taken: Record<string, { bytes: number; many: number }>;
    people: { name: string; bytes: number; many: number }[];
}
const query = { queryKey: ['tplx', 'options'], queryFn: () => get<All>(`${ADMIN}/options`) };

/** Who may do what, how much, and where templates lie. */
export default function Settings(props: { dirty: boolean; onDirty: (dirty: boolean) => void }) {
    const { data, error, refetch } = useQuery(query);
    return data ? <Sheet data={data} {...props} /> : <Pending error={error} again={() => void refetch()} />;
}

function Sheet({ data, dirty, onDirty }: { data: All; dirty: boolean; onDirty: (dirty: boolean) => void }) {
    const { t, size } = useWords();
    const client = useQueryClient();
    const [now, setNow] = useState(data.options);
    const [secret, setSecret] = useState('');
    const [busy, setBusy] = useState('');
    const [wrong, setWrong] = useState('');
    const set = (some: Partial<Options>) => {
        setNow({ ...now, ...some });
        onDirty(true);
    };
    const s3 = (some: Partial<Options['s3']>) => set({ s3: { ...now.s3, ...some } });
    const act = async (what: string, work: () => Promise<void>) => {
        setBusy(what);
        setWrong('');
        try {
            await work();
        } catch (problem) {
            setWrong(why(problem));
        } finally {
            setBusy('');
        }
    };
    const save = () =>
        act('save', async () => {
            const { data: saved } = await http.put<All>(`${ADMIN}/options`, { ...now, secret });
            client.setQueryData(query.queryKey, saved);
            setNow(saved.options);
            setSecret('');
            onDirty(false);
            toast.success(t('saved'));
        });
    const number = (what: 'space_mb' | 'count' | 'largest_mb' | 'files' | 'days', least: number, most?: number) => (
        <Field label={t(`set.${what}`)} help={least === 0 ? t('set.zero') : undefined}>
            {(id) => <NumberInput id={id} min={least} max={most} value={now[what]} onValueChange={(value) => set({ [what]: value ?? least })} />}
        </Field>
    );
    const total = Object.values(data.taken).reduce((all, one) => all + one.bytes, 0);
    return (
        <>
            <section className='tplx-box'>
                <h2>{t('set.may')}</h2>
                <Quiet>{t('set.may_help')}</Quiet>
                {(['make', 'share', 'export', 'bring'] as const).map((one) => (
                    <Switch key={one} checked={now[one]} onChange={(on) => set({ [one]: on })} label={t(`set.${one}`)} description={one === 'bring' ? t('set.bring_help') : undefined} controlPosition='end' />
                ))}
            </section>
            <section className='tplx-box'>
                <h2>{t('set.much')}</h2>
                <div className='tplx-fields'>
                    {number('space_mb', 0)}
                    {number('count', 0)}
                    {number('largest_mb', 1, 7000)}
                    {number('files', 10, 50_000)}
                    {number('days', 1, 90)}
                </div>
            </section>
            <section className='tplx-box'>
                <h2>{t('set.where')}</h2>
                <dl className='tplx-bill'>
                    <Fact name={t('set.taken')}>{size(total)}</Fact>
                    {data.free !== null && now.store === 'panel' && <Fact name={t('set.free')}>{size(data.free)}</Fact>}
                </dl>
                <Choices
                    columns
                    label={t('set.store')}
                    now={now.store}
                    onChange={(store) => set({ store })}
                    all={[
                        { id: 'panel', name: t('set.panel'), text: t('set.panel_help') },
                        { id: 's3', name: 'S3', text: t('set.s3_help') },
                    ]}
                />
                {now.store === 'panel' ? (
                    <Field label={t('set.folder')} help={t('set.folder_help')}>
                        {(id) => <Input id={id} dir='ltr' maxLength={180} autoComplete='off' placeholder={data.usual} value={now.folder} onChange={(event) => set({ folder: event.target.value })} />}
                    </Field>
                ) : (
                    <>
                        <div className='tplx-fields'>
                            <Field label={t('set.address')}>{(id) => <Input id={id} dir='ltr' autoComplete='off' placeholder='https://s3.eu-central-1.amazonaws.com' value={now.s3.address} onChange={(event) => s3({ address: event.target.value })} />}</Field>
                            <Field label={t('set.bucket')}>{(id) => <Input id={id} dir='ltr' autoComplete='off' value={now.s3.bucket} onChange={(event) => s3({ bucket: event.target.value })} />}</Field>
                            <Field label={t('set.region')}>{(id) => <Input id={id} dir='ltr' autoComplete='off' value={now.s3.region} onChange={(event) => s3({ region: event.target.value })} />}</Field>
                            <Field label={t('set.key')}>{(id) => <Input id={id} dir='ltr' autoComplete='off' value={now.s3.key} onChange={(event) => s3({ key: event.target.value })} />}</Field>
                            <Field label={t('set.secret')} help={data.secret ? t('set.secret_set') : undefined}>
                                {(id) => (
                                    <Input
                                        id={id}
                                        dir='ltr'
                                        type='password'
                                        autoComplete='new-password'
                                        value={secret}
                                        onChange={(event) => {
                                            setSecret(event.target.value);
                                            onDirty(true);
                                        }}
                                    />
                                )}
                            </Field>
                        </div>
                        <Switch checked={now.s3.in_path} onChange={(in_path) => s3({ in_path })} label={t('set.in_path')} description={t('set.in_path_help')} controlPosition='end' />
                    </>
                )}
                <Quiet>{t('set.try')}</Quiet>
            </section>
            {data.people.length > 0 && (
                <section className='tplx-box'>
                    <h2>{t('set.people')}</h2>
                    <dl className='tplx-bill'>
                        {data.people.map((one) => (
                            <Fact key={one.name} name={one.name}>
                                {size(one.bytes)}
                            </Fact>
                        ))}
                    </dl>
                </section>
            )}
            <div className='tplx-box tplx-line tplx-save'>
                <div>{wrong ? <Wrong>{wrong}</Wrong> : <Quiet>{t(dirty ? 'set.changed' : 'saved')}</Quiet>}</div>
                <div className='tplx-buttons'>
                    <Button
                        isSecondary
                        disabled={dirty}
                        isLoading={busy === 'test'}
                        onClick={() =>
                            void act('test', async () => {
                                await http.post(`${ADMIN}/test`);
                                toast.success(t('set.works'));
                            })
                        }
                    >
                        {t('set.test')}
                    </Button>
                    <Button disabled={!dirty} isLoading={busy === 'save'} onClick={() => void save()}>
                        {t('save')}
                    </Button>
                </div>
            </div>
        </>
    );
}
