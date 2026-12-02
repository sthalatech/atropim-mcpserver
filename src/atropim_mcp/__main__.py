import logging
import os
import sys

from .config import load_config


def main() -> None:
    try:
        config = load_config()
    except ValueError as e:
        print(f"atropim-mcp-server: {e}", file=sys.stderr)
        sys.exit(1)
    logging.basicConfig(level=logging.INFO, stream=sys.stderr, format="%(asctime)s %(name)s %(message)s")

    if config.transport == "stdio":
        from .server import create_server

        create_server(config).run("stdio")
        return

    import uvicorn

    from .server import create_app

    uvicorn.run(
        create_app(config),
        host=config.host,
        port=config.port,
        # Client IPs for sign-in throttling come from X-Forwarded-For set by these proxies.
        proxy_headers=True,
        forwarded_allow_ips=os.environ.get("MCP_TRUSTED_PROXIES", "127.0.0.1"),
        server_header=False,
    )


if __name__ == "__main__":
    main()
