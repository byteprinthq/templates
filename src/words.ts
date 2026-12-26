import { plain } from './api';
import { useExtensionTranslation } from './spoken';

export type Say = (key: string, values?: Record<string, string | number>) => string;
/** The words of resources/lang/<language>/ui.php, from the build. Text for people never stands in the code. */
export function useWords() {
    const { t: say, locale, ready } = useExtensionTranslation('ui');
    const language = locale.slice(0, 2).toLowerCase();
    // The panel itself always reads from left to right, so the page says how its own words run.
    const dir = language === 'ar' ? ('rtl' as const) : undefined;
    // Names and amounts keep their own direction inside an Arabic sentence.
    const t: Say = dir ? (key, values = {}) => say(key, Object.fromEntries(Object.entries(values).map(([name, value]) => [name, typeof value === 'string' ? `\u2068${value}\u2069` : value]))) : (key, values) => say(key, values);
    plain.say = t;
    // Figures as they stand in the panel, and the day before the month.
    const how = locale.startsWith('en') ? 'en-GB' : language === 'ar' ? 'ar-u-nu-latn' : locale;
    const comma = language === 'ar' ? '، ' : language === 'zh' ? '、' : ', ';
    return {
        t,
        silent: !ready,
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
