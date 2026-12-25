import { Button, http } from '@pterodactyl/sdk';
import { useState } from 'react';
import { here, why, type Job } from './api';
import { Bar, Dot, Quiet, Wrong } from './parts';
import { useWords } from './words';

/** What people should read when something is over: "3 files that stood in the way were laid aside." */
export function useTold() {
    const { t } = useWords();
    return (job: Job) => ['lost', 'databases', 'tasks', 'beside', 'locked_kept', 'image_kept', 'hidden', 'scanned', 'odd', 'unscanned', 'no_backups'].filter((word) => job.told[word]).map((word) => t(`told.${word}`, { count: job.told[word]! }));
}

/** Something that runs, or how it ended. */
export function Working({ job, server, onChange }: { job: Job & { title: string | null }; server: string; onChange: () => void }) {
    const { t } = useWords();
    const told = useTold()(job);
    const [wrong, setWrong] = useState('');
    const running = job.status === 'running';
    const title = t(`job.${job.kind}`, { name: job.title ?? '' });
    const stop = async () => {
        setWrong('');
        try {
            await http.post(`${here(server)}/cancel`);
        } catch (error) {
            setWrong(why(error));
        }
        onChange();
    };
    return (
        <section className='tplx-box' aria-live='polite'>
            <div className='tplx-line'>
                <span className='tplx-state'>
                    <Dot tone={running ? 'wait' : job.status === 'done' ? 'good' : job.status === 'cancelled' ? 'quiet' : 'bad'} />
                    <span>
                        <span className='tplx-strong'>{title}</span>
                        <span className='tplx-quiet tplx:block'>{running ? (job.cancelling ? t('job.stopping') : t(`steps.${job.step}`)) : job.status === 'done' ? t('job.done') : job.note}</span>
                    </span>
                </span>
                {running && job.cancel && (
                    <Button isSecondary disabled={job.cancelling} onClick={() => void stop()}>
                        {t('job.stop')}
                    </Button>
                )}
            </div>
            {running && <Bar percent={job.percent} label={title} />}
            {!running && told.map((one) => <Quiet key={one}>{one}</Quiet>)}
            <Wrong>{wrong}</Wrong>
        </section>
    );
}
