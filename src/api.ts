import { http, httpErrorToHuman } from '@pterodactyl/sdk';
import { useCallback, useRef } from 'react';

export const HOME = '/api/client/extensions/templates';
export const ADMIN = '/api/admin/extensions/templates';
export const here = (uuid: string) => `/api/client/servers/${uuid}/extensions/templates`;

/** path, bytes, kind, may be run (or: has places to fill) */
export type FileRow = [string, number, string, number];

export interface Job {
    id: number;
    kind: 'look' | 'make' | 'put' | 'back' | 'new' | 'bring';
    status: 'running' | 'waiting' | 'done' | 'failed' | 'cancelled';
    step: string;
    steps: string[];
    percent: number;
    word: string | null;
    note: string | null;
    cancel: boolean;
    cancelling: boolean;
    template: number | null;
    version: number | null;
    at: number;
    finished: number | null;
    told: Record<string, number>;
}
export interface Version {
    id: number;
    number: number;
    note: string;
    at: number;
    packed: number;
    bytes: number;
    files: number;
    game: string;
    game_version: string | null;
}
export interface Template {
    id: number;
    name: string;
    text: string;
    all: boolean;
    foreign: boolean;
    eggs: number[];
    mine: boolean;
    from: string | null;
    picture: string | null;
    at: number;
    shared: number;
    newest: Version | null;
    versions: number;
}
export interface Egg {
    id: number;
    name: string;
}
export type Mode = 'ask' | 'random' | 'empty' | 'keep';
export interface Hole {
    id: string;
    kind: 'secret' | 'field' | 'port' | 'database';
    mode?: Mode;
    key: string;
    /** Stands only beside a secret: a host, a login. */
    side?: boolean;
    default?: string;
    places: string[];
}
export interface Task {
    name: string;
    minute: string;
    hour: string;
    day_of_month: string;
    month: string;
    day_of_week: string;
    is_active: boolean;
    tasks: { action: string; payload: string }[];
}
/** What a version holds beside its files. */
export interface Facts {
    egg: string;
    author: string;
    game_version: string | null;
    limits: { memory: number; disk: number; cpu: number; swap: number; io: number; databases: number; backups: number; ports: number } | null;
    start: { image: string; command: string | null; variables: { env: string; name: string; value?: string; hidden?: boolean }[] } | null;
    tasks: Task[];
    ports: number;
    databases: number;
    holes: Hole[];
    left: Record<string, { files: number; size: number }>;
    lost: [string, string][];
    contains: Record<string, number>;
    kept_out: [string, string][];
}

/** Filled in by useWords: the sentences of this extension, in the language of the reader. */
export const plain = { say: (key: string): string => key };

/** An answer that is a page and not data comes from something between the browser and the panel. */
const data = <T,>(got: T): T => {
    if (typeof got !== 'object' || got === null) throw new Error('no_answer');
    return got;
};

/** The sentence of this extension or the panel's own; for everything else a plain one, never "Network Error" or a status code. */
export function why(error: unknown): string {
    const from = (error as { response?: { status?: number; data?: { message?: unknown; word?: unknown; errors?: { detail?: unknown }[] } } } | null)?.response;
    if (typeof from?.data?.word === 'string' && typeof from.data.message === 'string') return from.data.message;
    if (from?.status === 429) return plain.say('slow_down');
    if (from && (from.status ?? 500) < 500 && typeof from.data?.errors?.[0]?.detail === 'string') return httpErrorToHuman(error);
    return plain.say(from || (error as Error | null)?.message === 'no_answer' ? 'no_answer' : 'offline');
}
export const wordOf = (error: unknown) => (error as { response?: { data?: { word?: string } } } | null)?.response?.data?.word;
const answered = (error: unknown) => ((error as { response?: { status?: number } } | null)?.response?.status ?? 500) < 500;

const draw = () => [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join('');

/** One key for one wish: pressing again after a cut connection is the same press and makes nothing twice. A clear answer ends the wish, and so does another one. */
export function usePress() {
    const held = useRef({ wish: '', key: '' });
    return useCallback(async <T,>(path: string, body: Record<string, unknown> = {}): Promise<T> => {
        const wish = path + JSON.stringify(body);
        if (held.current.wish !== wish) held.current = { wish, key: draw() };
        try {
            const got = data((await http.post<T>(path, { ...body, press: held.current.key })).data);
            held.current.wish = '';
            return got;
        } catch (error) {
            if (answered(error)) held.current.wish = '';
            throw error;
        }
    }, []);
}
export const get = async <T,>(path: string, params?: Record<string, string | number>) => data((await http.get<T>(path, { params })).data);

const wait = (ms: number) => new Promise((done) => setTimeout(done, ms));

/** Sends a file piece by piece. A piece whose answer was lost is sent again; the panel does not write it twice. */
export async function send(file: File, far: (percent: number) => void, gone: () => boolean): Promise<number> {
    const { data: begun } = await http.post<{ id: number; piece: number }>(`${HOME}/bring`, { size: file.size });
    let at = 0;
    for (let tries = 0; at < file.size && !gone(); ) {
        try {
            const { data } = await http.put<{ at: number }>(`${HOME}/bring/${begun.id}/bytes`, file.slice(at, at + begun.piece), { params: { at }, headers: { 'Content-Type': 'application/octet-stream' }, timeout: 300_000 });
            at = data.at;
            tries = 0;
            far(Math.floor((at / file.size) * 100));
        } catch (error) {
            if (answered(error) || ++tries > 4) throw error;
            await wait(1500 * tries);
        }
    }
    if (!gone()) await http.post(`${HOME}/bring/${begun.id}/read`);
    return begun.id;
}
