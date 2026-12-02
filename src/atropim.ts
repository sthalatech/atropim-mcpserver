export type ErrorCode =
  | 'AUTH_FAILED'
  | 'FORBIDDEN'
  | 'NOT_FOUND'
  | 'INVALID_REQUEST'
  | 'UNAVAILABLE'
  | 'TIMEOUT'
  | 'TOOL_NOT_ALLOWED';

export class AtroError extends Error {
  constructor(
    readonly code: ErrorCode,
    message: string,
    readonly status?: number,
  ) {
    super(message);
  }
}

export interface ClientOptions {
  url: string;
  token?: string;
  username?: string;
  password?: string;
  timeoutMs?: number;
  fetch?: typeof fetch;
}

export interface RequestOptions {
  query?: Record<string, unknown>;
  body?: unknown;
  headers?: Record<string, string>;
}

export interface ListResult<T = Record<string, unknown>> {
  total: number;
  list: T[];
}

/** Serialises nested values the way PHP parses them: where[0][value][]=a */
export function toQueryString(params: Record<string, unknown>): string {
  const out = new URLSearchParams();
  const walk = (key: string, value: unknown): void => {
    if (value === undefined || value === null) return;
    if (Array.isArray(value)) value.forEach((v, i) => walk(`${key}[${i}]`, v));
    else if (typeof value === 'object') {
      for (const [k, v] of Object.entries(value)) walk(`${key}[${k}]`, v);
    } else out.append(key, String(value));
  };
  for (const [k, v] of Object.entries(params)) walk(k, v);
  return out.toString();
}

function statusToCode(status: number): ErrorCode {
  if (status === 401) return 'AUTH_FAILED';
  if (status === 403) return 'FORBIDDEN';
  if (status === 404) return 'NOT_FOUND';
  if (status >= 500) return 'UNAVAILABLE';
  return 'INVALID_REQUEST';
}

const METADATA_TTL_MS = 5 * 60_000;
const metadataCache = new Map<string, { at: number; value: Promise<Metadata> }>();

export interface Metadata {
  scopes: Record<string, Record<string, unknown>>;
  entityDefs: Record<string, EntityDefs>;
}

export interface EntityDefs {
  fields?: Record<string, Record<string, unknown>>;
  links?: Record<string, Record<string, unknown>>;
  collection?: { textFilterFields?: string[]; sortBy?: string; asc?: boolean };
}

/** Thin REST client for the AtroCore API (`/api/*`). */
export class AtroClient {
  private token?: string;
  private readonly fetch: typeof fetch;

  constructor(private readonly opts: ClientOptions) {
    this.token = opts.token;
    this.fetch = opts.fetch ?? globalThis.fetch;
  }

  get baseUrl(): string {
    return this.opts.url;
  }

  async request<T = unknown>(method: string, path: string, options: RequestOptions = {}): Promise<T> {
    if (!this.token) await this.login();
    try {
      return await this.send<T>(method, path, options);
    } catch (e) {
      // Session tokens expire; re-login once when we hold credentials.
      if (e instanceof AtroError && e.code === 'AUTH_FAILED' && this.opts.username && this.opts.password) {
        await this.login();
        return this.send<T>(method, path, options);
      }
      throw e;
    }
  }

  get<T = unknown>(path: string, query?: Record<string, unknown>, headers?: Record<string, string>): Promise<T> {
    return this.request<T>('GET', path, { query, headers });
  }

  metadata(): Promise<Metadata> {
    const key = `${this.opts.url}|${this.token ?? this.opts.username}`;
    const hit = metadataCache.get(key);
    if (hit && Date.now() - hit.at < METADATA_TTL_MS) return hit.value;
    const value = this.get<Metadata>('/metadata');
    value.catch(() => metadataCache.delete(key));
    metadataCache.set(key, { at: Date.now(), value });
    return value;
  }

  private async login(): Promise<void> {
    const { username, password } = this.opts;
    if (!username || !password) throw new AtroError('AUTH_FAILED', 'No AtroPIM credentials configured');
    const basic = Buffer.from(`${username}:${password}`).toString('base64');
    const res = await this.send<{ authorizationToken?: string }>('GET', '/userSession', {
      headers: { Authorization: `Basic ${basic}`, 'Authorization-Token-Only': 'true' },
    }, false);
    if (!res.authorizationToken) throw new AtroError('AUTH_FAILED', 'Login returned no token');
    this.token = res.authorizationToken;
  }

  private async send<T>(method: string, path: string, options: RequestOptions, auth = true): Promise<T> {
    const qs = options.query ? toQueryString(options.query) : '';
    const url = `${this.opts.url}/api${path}${qs ? `?${qs}` : ''}`;
    const headers: Record<string, string> = { Accept: 'application/json', ...options.headers };
    if (auth && this.token) headers['Authorization-Token'] = this.token;
    if (options.body !== undefined) headers['Content-Type'] = 'application/json';

    let res: Response;
    try {
      res = await this.fetch(url, {
        method,
        headers,
        body: options.body === undefined ? undefined : JSON.stringify(options.body),
        signal: AbortSignal.timeout(this.opts.timeoutMs ?? 30_000),
      });
    } catch (e) {
      const err = e as Error;
      if (err.name === 'TimeoutError') throw new AtroError('TIMEOUT', `${method} ${path} timed out`);
      throw new AtroError('UNAVAILABLE', `${method} ${path} failed: ${err.message}`);
    }

    if (res.status === 304) return undefined as T; // AtroCore: PATCH with no changes
    const text = await res.text();
    if (!res.ok) {
      // Headers arrive as latin1; AtroCore writes UTF-8 messages into X-Status-Reason.
      const header = Buffer.from(res.headers.get('X-Status-Reason') ?? '', 'latin1').toString('utf8');
      const reason = header || text.slice(0, 500) || res.statusText;
      throw new AtroError(statusToCode(res.status), `${method} ${path}: ${reason}`, res.status);
    }
    if (!text) return undefined as T;
    try {
      return JSON.parse(text) as T;
    } catch {
      throw new AtroError('UNAVAILABLE', `${method} ${path}: non-JSON response`, res.status);
    }
  }
}
