import { createServer as createHttpServer, type IncomingMessage, type Server } from 'node:http';
import { StreamableHTTPServerTransport } from '@modelcontextprotocol/sdk/server/streamableHttp.js';
import type { Config } from './config.js';
import { createServer } from './server.js';

/** Bearer token from the caller, sent to AtroPIM as its Authorization-Token. */
export function bearer(req: IncomingMessage): string | undefined {
  const match = /^Bearer\s+(\S+)$/i.exec(req.headers.authorization ?? '');
  return match?.[1];
}

/**
 * Stateless Streamable HTTP transport. Each request gets its own MCP server
 * bound to the caller's AtroPIM token, so calls run as that user.
 */
export function startHttp(config: Config): Server {
  const fallback = config.token || (config.username && config.password);
  const http = createHttpServer(async (req, res) => {
    const url = new URL(req.url ?? '/', 'http://localhost');
    if (url.pathname === '/healthz') {
      res.writeHead(200, { 'Content-Type': 'text/plain' }).end('ok');
      return;
    }
    if (url.pathname !== '/mcp') {
      res.writeHead(404).end();
      return;
    }
    const token = bearer(req);
    if (!token && !fallback) {
      res.writeHead(401, { 'WWW-Authenticate': 'Bearer' }).end('AtroPIM token required');
      return;
    }
    const server = createServer(config, token ?? config.token);
    const transport = new StreamableHTTPServerTransport({ sessionIdGenerator: undefined });
    res.on('close', () => {
      void transport.close();
      void server.close();
    });
    try {
      await server.connect(transport);
      await transport.handleRequest(req, res);
    } catch (e) {
      console.error(e);
      if (!res.headersSent) res.writeHead(500).end();
    }
  });
  http.on('error', (e) => {
    console.error(`atropim-mcp-server: ${e.message}`);
    process.exit(1);
  });
  http.listen(config.port, config.host, () => {
    console.error(`atropim-mcp-server listening on http://${config.host}:${config.port}/mcp`);
  });
  return http;
}
