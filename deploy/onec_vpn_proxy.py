"""Loopback HTTP CONNECT transport for the demo 1C publication over OpenVPN."""

import argparse
import asyncio
from contextlib import suppress
from ipaddress import IPv4Address
from pathlib import Path
import re
import socket


HOST = "1c.dltkmsk.ru"
PORT = 443
HEADERS_LIMIT = 8192
UPSTREAM_TIMEOUT = 6
IDLE_TIMEOUT = 90
MAX_CONNECTIONS = 32


async def open_vpn_connection(address, device):
    if not (Path("/sys/class/net") / device / "tun_flags").is_file():
        raise OSError("VPN interface is unavailable")
    loop = asyncio.get_running_loop()
    upstream = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    try:
        # Even if the VPN route is removed, a socket bound to the tunnel cannot
        # fall back to the default network interface.
        upstream.setsockopt(socket.SOL_SOCKET, socket.SO_BINDTODEVICE, device.encode() + b"\0")
        upstream.setblocking(False)
        await asyncio.wait_for(loop.sock_connect(upstream, (str(address), PORT)), UPSTREAM_TIMEOUT)
        return await asyncio.open_connection(sock=upstream)
    except BaseException:
        upstream.close()
        raise


async def copy_stream(reader, writer):
    while data := await asyncio.wait_for(reader.read(65536), IDLE_TIMEOUT):
        writer.write(data)
        await asyncio.wait_for(writer.drain(), IDLE_TIMEOUT)
    writer.write_eof()


async def close_stream(writer):
    writer.close()
    with suppress(OSError):
        await writer.wait_closed()


async def reply(writer, status):
    writer.write(f"HTTP/1.1 {status}\r\n\r\n".encode("ascii"))
    await writer.drain()


async def tunnel(client_reader, client_writer, address, device):
    try:
        raw = await asyncio.wait_for(client_reader.readuntil(b"\r\n\r\n"), 5)
        request_line = raw.split(b"\r\n", 1)[0].split()
        if request_line not in ([b"CONNECT", f"{HOST}:{PORT}".encode(), b"HTTP/1.1"],
                                [b"CONNECT", f"{HOST}:{PORT}".encode(), b"HTTP/1.0"]):
            await reply(client_writer, "403 Forbidden")
            return
        try:
            server_reader, server_writer = await open_vpn_connection(address, device)
        except (OSError, TimeoutError):
            await reply(client_writer, "503 VPN Unavailable")
            return

        try:
            await reply(client_writer, "200 Connection Established")
            async with asyncio.TaskGroup() as streams:
                streams.create_task(copy_stream(client_reader, server_writer))
                streams.create_task(copy_stream(server_reader, client_writer))
        except* (OSError, TimeoutError):
            pass
        finally:
            await close_stream(server_writer)
    except (OSError, TimeoutError, asyncio.IncompleteReadError, asyncio.LimitOverrunError):
        pass
    finally:
        await close_stream(client_writer)


async def serve(port, address, device):
    slots = asyncio.Semaphore(MAX_CONNECTIONS)

    async def accept(reader, writer):
        if slots.locked():
            with suppress(OSError):
                await reply(writer, "503 Busy")
            await close_stream(writer)
            return
        async with slots:
            await tunnel(reader, writer, address, device)

    server = await asyncio.start_server(accept, "127.0.0.1", port, limit=HEADERS_LIMIT)
    async with server:
        await server.serve_forever()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--listen-port", required=True, type=int, choices=range(1024, 65536), metavar="PORT")
    parser.add_argument("--upstream", required=True, type=IPv4Address)
    parser.add_argument("--device", required=True)
    args = parser.parse_args()
    if not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9_.-]{0,14}", args.device):
        parser.error("VPN device must be a Linux interface name")
    asyncio.run(serve(args.listen_port, args.upstream, args.device))


if __name__ == "__main__":
    main()
