#!/usr/bin/env node
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import { loadConfig } from './config.js';
import { startHttp } from './http.js';
import { createServer } from './server.js';

try {
  const config = loadConfig();
  if (config.transport === 'http') startHttp(config);
  else await createServer(config).connect(new StdioServerTransport());
} catch (e) {
  console.error(`atropim-mcp-server: ${(e as Error).message}`);
  process.exit(1);
}
