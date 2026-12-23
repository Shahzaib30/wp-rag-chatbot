"""Operator commands: python -m wprag.cli <command>."""

import argparse
import asyncio
import sys
from uuid import UUID

from wprag.api.admin import (
    SITE_FIELDS,
    create_site,
    delete_site,
    issue_key,
    list_sites,
    revoke_key,
    update_site,
)
from wprag.db import dispose_engine
from wprag.errors import ApiError


def _parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog="python -m wprag.cli")
    commands = parser.add_subparsers(dest="command", required=True)

    create = commands.add_parser("create-site", help="add a site and print its first key")
    create.add_argument("--name", required=True)
    create.add_argument("--origin", action="append", required=True, dest="origins")

    change = commands.add_parser("update-site", help="change the settings given, and print all")
    change.add_argument("--name")
    change.add_argument(
        "--origin", action="append", dest="allowed_origins", help="replaces all; repeat for more"
    )
    change.add_argument("--language")
    change.add_argument("--dont-know-text")
    change.add_argument("--monthly-message-cap", type=int)
    change.add_argument("--max-concurrent-chats", type=int)
    change.add_argument("--retention-days", type=int)

    commands.add_parser("list-sites", help="print every site and the ids of its active keys")

    issue = commands.add_parser("issue-key", help="print a new key for a site")
    revoke = commands.add_parser("revoke-key", help="stop a key from working")
    delete = commands.add_parser("delete-site", help="delete a site and everything it holds")
    for command in (change, issue, revoke, delete):
        command.add_argument("site_id", type=UUID)
    revoke.add_argument("kid")
    return parser


def _print_site(site_id: UUID, values: dict) -> None:
    print(f"site id: {site_id}")
    for name, value in values.items():
        value = ", ".join(value) if isinstance(value, list) else str(value)
        print(f"{name}: {' '.join(value.split())}")


async def _run(args: argparse.Namespace) -> None:
    try:
        match args.command:
            case "create-site":
                site = await create_site(args.name, args.origins)
                print(f"site id: {site.id}")
                print(f"key: {await issue_key(site.id)}")
            case "update-site":
                site = await update_site(
                    args.site_id, **{field: getattr(args, field) for field in SITE_FIELDS}
                )
                _print_site(site.id, {field: getattr(site, field) for field in SITE_FIELDS})
            case "list-sites":
                for i, site in enumerate(await list_sites()):
                    if i:
                        print()
                    _print_site(
                        site["id"],
                        {
                            "name": site["name"],
                            "allowed_origins": site["allowed_origins"],
                            "created": site["created_at"].isoformat(),
                            "active keys": site["active_keys"],
                        },
                    )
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
