"""Minimal gasrent API client."""
import os

import requests

BASE = os.environ.get("GASRENT_BASE", "https://gasrent.click/api/v1")


class GasrentError(Exception):
    def __init__(self, status, error_code):
        super().__init__(f"{status} {error_code}")
        self.status = status
        self.error_code = error_code


def api(path, method="GET", body=None, auth=True, timeout=60):
    headers = {}
    if auth:
        key = os.environ.get("GASRENT_KEY")
        if not key:
            raise SystemExit("Set GASRENT_KEY")
        headers["X-API-KEY"] = key
    r = requests.request(method, BASE + path, json=body, headers=headers, timeout=timeout)
    try:
        data = r.json()
    except ValueError:
        data = {}
    if not r.ok:
        raise GasrentError(r.status_code, data.get("error_code", "error"))
    return data
