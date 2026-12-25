import type { ReactNode } from 'react';
import type { Template } from './api';
import { Parts, Quiet } from './parts';
import { useWords } from './words';

/** A template as people see it. */
export default function Card({ one, onOpen, children }: { one: Template; onOpen?: () => void; children?: ReactNode }) {
    const { t, size, day } = useWords();
    const { newest } = one;
    return (
        <article className='tplx-card'>
            {one.picture && <img src={one.picture} alt='' loading='lazy' />}
            <div className='tplx-card-body'>
                <h2>
                    {onOpen ? (
                        <button type='button' className='tplx-link' onClick={onOpen}>
                            <bdi>{one.name}</bdi>
                        </button>
                    ) : (
                        <bdi>{one.name}</bdi>
                    )}
                </h2>
                {one.text && <p className='tplx-quiet'>{one.text}</p>}
                {newest && (
                    <Quiet>
                        <Parts all={[newest.game, newest.game_version, newest.files > 0 ? t('files.folder', { count: newest.files, size: size(newest.bytes) }) : t('card.no_files')]} />
                    </Quiet>
                )}
                {newest && (
                    <Quiet>
                        <Parts all={[t('card.version', { number: newest.number, day: day(newest.at) }), one.from && t('card.from', { name: one.from }), one.all && t('card.all'), one.shared > 0 && t('card.shared', { count: one.shared }), one.foreign && t('card.foreign')].map((part) => part || null)} />
                    </Quiet>
                )}
                {children && <div className='tplx-card-end'>{children}</div>}
            </div>
        </article>
    );
}
