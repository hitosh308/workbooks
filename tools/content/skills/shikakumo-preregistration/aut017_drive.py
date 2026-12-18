"""Drive exchange for fixed 08C input and 08D submissions."""

import json
import secrets
import urllib.parse
import urllib.request

import contract as c
from aut017_input import DRIVE_ID, JSON_LIMIT, LIMIT, within

BASE = "https://www.googleapis.com"
FIELDS = "id,name,mimeType,parents,trashed,properties,size,sha256Checksum,version"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


class Drive:
    def __init__(self, token):
        c.require(c.text(token) and "\r" not in token and "\n" not in token, "Drive token is missing or invalid")
        self.opener = urllib.request.build_opener(NoRedirect)
        self.headers = {"Authorization": "Bearer " + token, "Accept-Encoding": "identity"}

    def request(self, path, query, limit, *, body=None, media=None):
        headers = self.headers | ({"Content-Type": media} if media else {})
        request = urllib.request.Request(BASE + path + "?" + urllib.parse.urlencode(query), data=body, headers=headers)
        with self.opener.open(request, timeout=60) as response:
            within(int(response.headers.get("Content-Length", 0)) <= limit, "Drive response exceeds capacity")
            raw = response.read(limit + 1)
        within(len(raw) <= limit, "Drive response exceeds capacity")
        return raw

    @staticmethod
    def normalize(record):
        return record | {"size": int(record["size"]), "properties": record.get("properties", {})}

    def metadata(self, ident):
        c.require(DRIVE_ID.fullmatch(ident), "invalid Drive file ID")
        return self.normalize(c.parse(self.request(f"/drive/v3/files/{ident}", {"fields": FIELDS}, 262144)))

    def read(self, ident, limit):
        c.require(DRIVE_ID.fullmatch(ident), "invalid Drive file ID")
        raw = self.request(f"/drive/v3/files/{ident}", {"alt": "media"}, limit)
        return raw, self.metadata(ident)

    def publication(self, trust):
        observations = {}
        payloads = []
        for role, limit in (("queue", JSON_LIMIT), ("day", LIMIT)):
            before = self.metadata(trust[role + "_id"])
            within(before["size"] <= limit, "fixed Drive file exceeds capacity")
            raw, after = self.read(trust[role + "_id"], limit)
            observations[role] = [before, after]
            payloads.append(raw)
        return (*payloads, observations)

    def inventory(self, folder, prefix):
        c.require(DRIVE_ID.fullmatch(folder) and DRIVE_ID.fullmatch(prefix), "invalid Drive folder or prefix")
        query = {
            "q": f"'{folder}' in parents and trashed = false and name contains '{prefix}'",
            "fields": f"nextPageToken,incompleteSearch,files({FIELDS})", "pageSize": 100,
        }
        files = []
        for _ in range(10):
            page = c.parse(self.request("/drive/v3/files", query, 262144))
            if page.get("incompleteSearch"):
                break
            files.extend(self.normalize(row) for row in page["files"])
            if not page.get("nextPageToken"):
                return {"folder_id": folder, "complete": True, "files": files}
            query["pageToken"] = page["nextPageToken"]
        return {"folder_id": folder, "complete": False, "files": files}

    def upload(self, folder, name, raw):
        c.require(DRIVE_ID.fullmatch(folder), "invalid Drive submission folder")
        boundary = secrets.token_hex().encode()
        headers = b"--" + boundary + b"\r\nContent-Type: "
        metadata = json.dumps({"name": name, "mimeType": "application/zip", "parents": [folder]}).encode()
        body = (headers + b"application/json; charset=UTF-8\r\n\r\n" + metadata + b"\r\n"
                + headers + b"application/zip\r\n\r\n" + raw + b"\r\n--" + boundary + b"--\r\n")
        self.request("/upload/drive/v3/files", {"uploadType": "multipart", "fields": "id"}, 262144,
                     body=body, media="multipart/related; boundary=" + boundary.decode())
