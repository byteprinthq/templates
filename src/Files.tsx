import { Checkbox } from '@pterodactyl/sdk';
import { useMemo, useState } from 'react';
import type { FileRow } from './api';
import { useWords } from './words';

export interface Choice {
    kinds: Record<string, boolean>;
    paths: Record<string, boolean>;
}
export const above = (path: string) => (path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '');

/** The same rule as Sorts::taken() in PHP: the nearest word counts. */
export function takes({ kinds, paths }: Choice, path: string, kind: string, usual: string[], never: string[]): boolean {
    if (never.includes(kind)) return false;
    for (let at = path; at !== ''; at = above(at)) {
        if (at in paths) return paths[at]!;
    }
    return kinds[kind] ?? usual.includes(kind);
}

interface Folder {
    folders: Map<string, Folder>;
    files: FileRow[];
    count: number;
    size: number;
    taken: number;
    can: number;
}
const empty = (): Folder => ({ folders: new Map(), files: [], count: 0, size: 0, taken: 0, can: 0 });

/** Files folder by folder, with their sizes. With `choose` each can be taken or left out. */
export default function Files({ files, taken, never = [], choose }: { files: FileRow[]; taken?: (path: string, kind: string) => boolean; never?: string[]; choose?: (path: string, on: boolean) => void }) {
    const { t, size } = useWords();
    const [open, setOpen] = useState<Set<string>>(new Set());
    const [more, setMore] = useState(200);
    const root = useMemo(() => {
        const top = empty();
        for (const file of files) {
            const on = taken ? taken(file[0], file[2]) : true;
            const parts = file[0].split('/');
            let at = top;
            for (let deep = 0; ; deep++) {
                at.count++;
                at.size += file[1];
                if (on) at.taken++;
                if (!never.includes(file[2])) at.can++;
                if (deep === parts.length - 1) break;
                const name = parts[deep]!;
                if (!at.folders.has(name)) at.folders.set(name, empty());
                at = at.folders.get(name)!;
            }
            at.files.push(file);
        }
        return top;
    }, [files, taken, never]);

    const rows: React.ReactNode[] = [];
    const walk = (folder: Folder, path: string, deep: number) => {
        for (const [name, one] of [...folder.folders].sort(([a], [b]) => a.localeCompare(b))) {
            const at = path ? `${path}/${name}` : name;
            const shown = open.has(at);
            rows.push(
                <li key={at} className='tplx-file' style={{ '--deep': deep } as React.CSSProperties} data-out={one.taken === 0 || undefined}>
                    {choose && <Checkbox aria-label={t('files.take', { name })} disabled={one.can === 0} checked={one.taken > 0 && one.taken === one.can} indeterminate={one.taken > 0 && one.taken < one.can} onChange={() => choose(at, one.taken < one.can)} />}
                    <button
                        type='button'
                        className='tplx-name'
                        aria-expanded={shown}
                        onClick={() =>
                            setOpen((now) => {
                                const next = new Set(now);
                                if (!next.delete(at)) next.add(at);
                                return next;
                            })
                        }
                    >
                        <bdi>{name}</bdi>
                    </button>
                    <span className='tplx-quiet'>{t('files.folder', { count: one.count, size: size(one.size) })}</span>
                </li>
            );
            if (shown) walk(one, at, deep + 1);
        }
        for (const [file, bytes, kind] of folder.files) {
            const on = taken ? taken(file, kind) : true;
            const name = file.slice(path ? path.length + 1 : 0);
            rows.push(
                <li key={file} className='tplx-file' style={{ '--deep': deep } as React.CSSProperties} data-out={!on || undefined}>
                    {choose && <Checkbox aria-label={t('files.take', { name })} disabled={never.includes(kind)} checked={on} onChange={(next) => choose(file, next)} />}
                    <span className='tplx-name'>
                        <bdi>{name}</bdi>
                    </span>
                    <span className='tplx-quiet'>{never.includes(kind) ? t(`kinds.${kind}`) : size(bytes)}</span>
                </li>
            );
        }
    };
    walk(root, '', 0);
    return (
        <ul className='tplx-files' aria-label={t('files.title')}>
            {rows.slice(0, more)}
            {rows.length > more && (
                <li className='tplx-file'>
                    <button type='button' className='tplx-link' onClick={() => setMore(more + 500)}>
                        {t('files.more', { count: rows.length - more })}
                    </button>
                </li>
            )}
        </ul>
    );
}
