export const JAKARTA_TIMEZONE = "Asia/Jakarta";

const HAS_TIMEZONE_RE = /(?:Z|[+-]\d{2}:?\d{2})$/i;
const DATE_ONLY_RE = /^\d{4}-\d{2}-\d{2}$/;
const LOCAL_DATETIME_RE = /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/;

export type WibFormatOptions = Intl.DateTimeFormatOptions & {
  fallback?: string;
  withWib?: boolean;
};

export type WibDateOptions = Intl.DateTimeFormatOptions & {
  fallback?: string;
};

export type WibTimeOptions = {
  fallback?: string;
  withWib?: boolean;
};

export type WibTimeRangeOptions = {
  fallback?: string;
  withWib?: boolean;
  separator?: string;
  includeDate?: boolean;
  dateOptions?: Intl.DateTimeFormatOptions;
};

function normalizeWithDefaultOffset(
  value: string | Date | null | undefined,
  defaultOffset: "Z" | "+07:00",
): Date | null {
  if (value instanceof Date) {
    return Number.isNaN(value.getTime()) ? null : value;
  }
  if (!value) return null;

  const trimmed = String(value).trim();
  if (!trimmed) return null;

  let normalized = trimmed;
  if (DATE_ONLY_RE.test(trimmed)) {
    normalized = `${trimmed}T00:00:00+07:00`;
  } else if (!HAS_TIMEZONE_RE.test(trimmed) && LOCAL_DATETIME_RE.test(trimmed)) {
    const withT = trimmed.replace(" ", "T");
    const hasSeconds = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/.test(withT);
    normalized = `${hasSeconds ? withT : `${withT}:00`}${defaultOffset}`;
  }

  const parsed = new Date(normalized);
  return Number.isNaN(parsed.getTime()) ? null : parsed;
}

/**
 * Parses API/persisted date strings into an instant. Naive datetime strings
 * lacking an explicit offset (`YYYY-MM-DD HH:mm:ss` or `YYYY-MM-DDTHH:mm:ss`)
 * are normalized as UTC (`Z`) so formatting to Asia/Jakarta (WIB) never shifts
 * them -7 hours in WIB browsers, while zoned strings (`Z` or `±HH:MM`) are
 * preserved untouched. Date-only strings (`YYYY-MM-DD`) stay Jakarta midnight.
 */
export function parseJakartaDateTime(value?: string | Date | null): Date | null {
  return normalizeWithDefaultOffset(value, "Z");
}

/**
 * Parses Jakarta wall-clock picker values (e.g. `<input type="datetime-local">`
 * or `${date}T${time}` schedule inputs) where an unzoned string represents
 * WIB (`+07:00`) rather than UTC.
 */
export function parseJakartaInput(value?: string | Date | null): Date | null {
  return normalizeWithDefaultOffset(value, "+07:00");
}

export function toJakartaDateInput(value: Date | string | null = new Date()): string {
  const date = parseJakartaDateTime(value);
  if (!date) return "";
  return new Intl.DateTimeFormat("en-CA", {
    timeZone: JAKARTA_TIMEZONE,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).format(date);
}

export function toJakartaDateTimeInput(value?: string | Date | null): string {
  const date = parseJakartaDateTime(value);
  if (!date) return "";

  const parts = new Intl.DateTimeFormat("en-CA", {
    timeZone: JAKARTA_TIMEZONE,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
    hour: "2-digit",
    minute: "2-digit",
    hour12: false,
  }).formatToParts(date);

  const map = Object.fromEntries(parts.map((part) => [part.type, part.value]));
  const hour = map.hour === "24" ? "00" : map.hour;
  return `${map.year}-${map.month}-${map.day}T${hour}:${map.minute}`;
}

export function addJakartaDays(dateInput: string, days: number): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dateInput.slice(0, 10));
  if (!match) return dateInput;
  const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]) + days));
  return date.toISOString().slice(0, 10);
}

export function jakartaIsoWeekday(dateInput: string): number {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dateInput.slice(0, 10));
  if (!match) return 1;
  const day = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]))).getUTCDay();
  return ((day + 6) % 7) + 1;
}

export function formatWibDateTime(
  value?: string | Date | null,
  options: WibFormatOptions = {},
): string {
  const { fallback = "-", withWib = true, ...intlOptions } = options;
  const date = parseJakartaDateTime(value);
  if (!date) return fallback;

  const hasExplicitFields = Boolean(
    intlOptions.dateStyle ||
      intlOptions.timeStyle ||
      intlOptions.weekday ||
      intlOptions.era ||
      intlOptions.year ||
      intlOptions.month ||
      intlOptions.day ||
      intlOptions.hour ||
      intlOptions.minute ||
      intlOptions.second,
  );

  const resolvedOptions: Intl.DateTimeFormatOptions = hasExplicitFields
    ? { ...intlOptions, timeZone: JAKARTA_TIMEZONE }
    : { dateStyle: "medium", timeStyle: "short", ...intlOptions, timeZone: JAKARTA_TIMEZONE };

  const formatted = new Intl.DateTimeFormat("id-ID", resolvedOptions).format(date);
  return withWib ? `${formatted} WIB` : formatted;
}

export function formatWibDate(
  value?: string | Date | null,
  options: WibDateOptions = {},
): string {
  const { fallback = "-", ...intlOptions } = options;
  const date = parseJakartaDateTime(value);
  if (!date) return fallback;

  const hasExplicitFields = Boolean(
    intlOptions.dateStyle ||
      intlOptions.weekday ||
      intlOptions.era ||
      intlOptions.year ||
      intlOptions.month ||
      intlOptions.day,
  );

  const resolvedOptions: Intl.DateTimeFormatOptions = hasExplicitFields
    ? { ...intlOptions, timeZone: JAKARTA_TIMEZONE }
    : { day: "numeric", month: "long", year: "numeric", ...intlOptions, timeZone: JAKARTA_TIMEZONE };

  return new Intl.DateTimeFormat("id-ID", resolvedOptions).format(date);
}

export function formatWibTime(
  value?: string | Date | null,
  options: WibTimeOptions = {},
): string {
  const { fallback = "-", withWib = true } = options;
  const date = parseJakartaDateTime(value);
  if (!date) return fallback;

  const formatted = new Intl.DateTimeFormat("id-ID", {
    hour: "2-digit",
    minute: "2-digit",
    timeZone: JAKARTA_TIMEZONE,
  }).format(date);
  return withWib ? `${formatted} WIB` : formatted;
}

export function formatWibTimeRange(
  start?: string | Date | null,
  end?: string | Date | null,
  options: WibTimeRangeOptions = {},
): string {
  const {
    fallback = "-",
    withWib = true,
    separator = "–",
    includeDate = false,
    dateOptions = { weekday: "short", day: "numeric", month: "short" },
  } = options;

  const startDate = parseJakartaDateTime(start);
  if (!startDate) return fallback;

  const startLabel = formatWibTime(startDate, { withWib: false });
  const endDate = parseJakartaDateTime(end);
  const rangeLabel = endDate
    ? `${startLabel}${separator}${formatWibTime(endDate, { withWib: false })}`
    : startLabel;

  const timePart = withWib ? `${rangeLabel} WIB` : rangeLabel;
  if (!includeDate) return timePart;

  return `${formatWibDate(startDate, dateOptions)} · ${timePart}`;
}

export function formatAccountDate(value?: string | null) {
  return formatWibDateTime(value, {
    dateStyle: "long",
    timeStyle: "short",
    fallback: "belum tercatat",
    withWib: true,
  });
}

export function formatDateOnly(value?: string | null) {
  return formatWibDate(value ? value.slice(0, 10) : null, {
    day: "numeric",
    month: "long",
    year: "numeric",
    fallback: "belum tercatat",
  });
}

export function dateInputValue(date = new Date()) {
  return toJakartaDateInput(date);
}
