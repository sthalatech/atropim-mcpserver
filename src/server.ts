import { createRequire } from 'node:module';
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { AtroClient } from './atropim.js';
import type { Config } from './config.js';
import { GROUP_INFO, Policy } from './groups.js';
import { registerTools } from './tools.js';

const { name: NAME, version: VERSION } = createRequire(import.meta.url)('../package.json') as { name: string; version: string };

const INSTRUCTIONS = `Tools for an AtroPIM / AtroCore product information system.
Typical flow: list_entities -> describe_entity -> search_records -> get_record / get_attribute_values.
Every call runs with the permissions of the authenticated AtroPIM user, limited by the enabled tool groups.
Results carry deepLink URLs; give them to the user so they can open the record in AtroPIM.
Enabled tool groups:`;

export function createServer(config: Config, token = config.token): McpServer {
  const client = new AtroClient({
    url: config.url,
    token,
    // Credentials are only a fallback for the server's own identity, never for a caller's token.
    ...(token === config.token && { username: config.username, password: config.password }),
    timeoutMs: config.timeoutMs,
  });
  const groups = [...config.groups].map((g) => `- ${g}: ${GROUP_INFO[g]}`).join('\n');
  const server = new McpServer({ name: NAME, version: VERSION }, { instructions: `${INSTRUCTIONS}\n${groups}` });
  registerTools(server, { client, publicUrl: config.publicUrl, policy: new Policy(config.groups) });
  return server;
}
