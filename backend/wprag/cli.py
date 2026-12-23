"""Operator commands: python -m wprag.cli <command>."""

import argparse
import asyncio
import sys
from uuid import UUID

from wprag.api.admin import create_site, delete_site, issue_key, revoke_key
from wprag.db import dispose_engine
from wprag.errors import ApiError


def _parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog="python -m wprag.cli")
    commands = parser.add_subparsers(dest="command", required=True)

    create = commands.add_parser("create-site", help="add a site and print its first key")
    create.add_argument("--name", required=True)
    create.add_argument("--origin", action="append", required=True, dest="origins")

    issue = commands.add_parser("issue-key", help="print a new key for a site")
    revoke = commands.add_parser("revoke-key", help="stop a key from working")
    delete = commands.add_parser("delete-site", help="delete a site and everything it holds")
    for command in (issue, revoke, delete):
        command.add_argument("site_id", type=UUID)
    revoke.add_argument("kid")
    return parser


async def _run(args: argparse.Namespace) -> None:
    try:
        match args.command:
            case "create-site":
                site = await create_site(args.name, args.origins)
                print(f"site id: {site.id}")
                print(f"key: {await issue_key(site.id)}")
            case "issue-key":
                print(f"key: {await issue_key(args.site_id)}")
            case "revoke-key":
                await revoke_key(args.site_id, args.kid)
            case "delete-site":
                await delete_site(args.site_id)
    finally:
        await dispose_engine()


def main() -> None:
    try:
        asyncio.run(_run(_parser().parse_args()))
    except ApiError as error:
        sys.exit(error.message)


if __name__ == "__main__":
    main()
