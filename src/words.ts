import { http, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

import { plain } from './api';

export type Say = (key: string, values?: Record<string, string | number>) => string;
type Words = { [key: string]: string | Words };

const GROUP = 'ext-templates::ui';

async function load(language: string): Promise<Words> {
    const { data } = await http.get<Record<string, Record<string, Words>>>('/locales/locale.json', { params: { locale: language, namespace: GROUP } });
    return data[language]?.[GROUP] ?? {};
}

function find(words: Words | undefined, key: string): string | undefined {
    const found = key.split('.').reduce<string | Words | undefined>((from, part) => (typeof from === 'object' ? from[part] : undefined), words);
    return typeof found === 'string' ? found : undefined;
}

/** The form of a sentence for a number, "left_few", when the language has one; else the sentence itself. */
const read = (words: Words | undefined, key: string, count: string | number | undefined, language: string) =>
    (typeof count === 'number' ? find(words, `${key}_${new Intl.PluralRules(language).select(count)}`) : undefined) ?? find(words, key);
const fill = (text: string, values: Record<string, string | number>) => text.replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => String(values[name] ?? all));

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * For any language but English the panel asks its own route for two at once ("ar+en"), and that route refuses. Then people
 * would read the names of the words, so in that case each language is asked for by itself.
 */
export function useWords() {
    const { t: panel, locale, ready } = useExtensionTranslation('ui');
    const missing = panel('title') === 'title';
    const language = locale.slice(0, 2).toLowerCase();
    const { data, isError } = useQuery({
        queryKey: ['tplx', 'words', language],
        queryFn: () => Promise.all([load(language).catch(() => ({})), load('en')]),
        enabled: missing && ready,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const own: Say = (key, values = {}) => (data ? fill(read(data[0], key, values.count, language) ?? read(data[1], key, values.count, 'en') ?? key, values) : isError ? key : '');
    // The panel itself always reads from left to right, so the page says how its own words run.
    const dir = language === 'ar' ? ('rtl' as const) : undefined;
    const say: Say = missing ? own : panel;
    // Names and amounts keep their own direction inside an Arabic sentence.
    const t: Say = dir ? (key, values = {}) => say(key, Object.fromEntries(Object.entries(values).map(([name, value]) => [name, typeof value === 'string' ? `\u2068${value}\u2069` : value]))) : say;
    plain.say = t;
    // Figures as they stand in the panel, and the day before the month.
    const how = locale.startsWith('en') ? 'en-GB' : language === 'ar' ? 'ar-u-nu-latn' : locale;
    const comma = language === 'ar' ? '، ' : language === 'zh' ? '、' : ', ';
    return {
        t,
        silent: missing && !data && !isError,
        locale,
        dir,
        number: (value: number) => new Intl.NumberFormat(how).format(value),
        day: (at: number) => new Intl.DateTimeFormat(how, { day: 'numeric', month: 'short', year: 'numeric' }).format(at * 1000),
        moment: (at: number) => new Intl.DateTimeFormat(how, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(at * 1000),
        /** "4.2 MB", "512 KB" */
        size: (bytes: number) => {
            const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte'] as const;
            const at = Math.min(units.length - 1, bytes < 1 ? 0 : Math.floor(Math.log2(bytes) / 10));
            return new Intl.NumberFormat(how, { style: 'unit', unit: units[at], maximumFractionDigits: bytes / 1024 ** at < 10 && at > 0 ? 1 : 0 }).format(bytes / 1024 ** at);
        },
        comma,
        names: (all: string[]) => all.join(comma),
    };
}
