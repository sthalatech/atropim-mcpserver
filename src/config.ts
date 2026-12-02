import { parseGroups, type Group } from './groups.js';

export interface Config {
  url: string;
  publicUrl: string;
  token?: string;
  username?: string;
  password?: string;
  timeoutMs: number;
  groups: Set<Group>;
  transport: 'stdio' | 'http';
  host: string;
  port: number;
}

function trimSlash(url: string): string {
  return url.replace(/\/+$/, '');
}

export function loadConfig(env: NodeJS.ProcessEnv = process.env, argv: string[] = process.argv): Config {
  const url = env.ATROPIM_URL;
  if (!url) throw new Error('ATROPIM_URL is required');

  const transport = argv.includes('--http') || env.MCP_TRANSPORT === 'http' ? 'http' : 'stdio';
  const hasPassword = Boolean(env.ATROPIM_USERNAME && env.ATROPIM_PASSWORD);
  if (transport === 'stdio' && !env.ATROPIM_TOKEN && !hasPassword) {
    throw new Error('Set ATROPIM_TOKEN, or ATROPIM_USERNAME and ATROPIM_PASSWORD');
  }

  return {
    url: trimSlash(url),
    publicUrl: trimSlash(env.ATROPIM_PUBLIC_URL || url),
    token: env.ATROPIM_TOKEN || undefined,
    username: env.ATROPIM_USERNAME || undefined,
    password: env.ATROPIM_PASSWORD || undefined,
    timeoutMs: Number(env.ATROPIM_TIMEOUT_MS) || 30_000,
    groups: parseGroups(env.ATROPIM_TOOL_GROUPS),
    transport,
    host: env.MCP_HOST || '127.0.0.1',
    port: Number(env.MCP_PORT) || 3000,
  };
}
