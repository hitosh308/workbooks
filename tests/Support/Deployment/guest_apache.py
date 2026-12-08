"""Loopback TLS, simulated upstream closure, and real Apache Basic authentication."""

from contextlib import contextmanager
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import time


def free_port():
    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        return listener.getsockname()[1]


@contextmanager
def serve(base, public):
    modules = Path(os.environ["DEPLOY_TEST_MODULES"])
    php_module = os.environ.get("DEPLOY_TEST_PHP_MODULE", str(modules / "libphp8.4.so"))
    tls, http = free_port(), free_port()
    cert, key = base / "tls.pem", base / "tls-key.pem"
    subprocess.run(
        [
            "openssl",
            "req",
            "-x509",
            "-newkey",
            "rsa:2048",
            "-nodes",
            "-days",
            "1",
            "-subj",
            "/CN=guest03.test",
            "-addext",
            "subjectAltName=DNS:guest03.test",
            "-keyout",
            key,
            "-out",
            cert,
        ],
        check=True,
        capture_output=True,
    )
    password = secrets.token_hex(16)
    auth = base / "owner.htpasswd"
    password_hash = subprocess.run(
        ["openssl", "passwd", "-apr1", "-stdin"],
        input=password + "\n",
        check=True,
        capture_output=True,
        text=True,
    ).stdout
    auth.write_text("fixture-owner:" + password_hash)
    loading = "\n".join(
        f'LoadModule {name}_module "{modules}/mod_{name}.so"'
        for name in (
            "mpm_prefork",
            "authn_core",
            "authz_core",
            "authz_host",
            "auth_basic",
            "authn_file",
            "authz_user",
            "dir",
            "mime",
            "ssl",
            "rewrite",
            "headers",
        )
    )
    conf = base / "httpd.conf"
    conf.write_text(
        rf"""
ServerRoot "{base}"
ServerName guest03.test
Listen 127.0.0.1:{tls}
Listen 127.0.0.1:{http}
PidFile "{base}/httpd.pid"
ErrorLog "{base}/apache.log"
{loading}
LoadModule php_module "{php_module}"
php_flag display_errors off
TypesConfig /etc/mime.types
DocumentRoot "{public}"
<Directory "{public}">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
    <If "-f '{base}/smoke-active'">
        AuthType Basic
        AuthName "Local owner"
        AuthUserFile "{auth}"
        Require valid-user
    </If>
</Directory>
<FilesMatch "^index\.php$">
    SetHandler application/x-httpd-php
</FilesMatch>
<VirtualHost 127.0.0.1:{tls}>
    SSLEngine on
    SSLCertificateFile "{cert}"
    SSLCertificateKeyFile "{key}"
    RewriteEngine On
    RewriteCond "{base}/closed" -f
    RewriteRule ^ - [R=503,L]
</VirtualHost>
Header always set Cache-Control "no-store"
"""
    )
    curl = shutil.which("curl")
    common = [curl, "-q", "--silent", "--show-error", "--noproxy", "*", "--cacert", str(cert)]
    daemon = subprocess.Popen(
        [os.environ["DEPLOY_TEST_HTTPD"], "-DFOREGROUND", "-f", conf],
        stdout=subprocess.DEVNULL,
        stderr=subprocess.PIPE,
        start_new_session=True,
    )

    def request(path, *, use_tls=True, owner=False, wrong_host=False):
        port, scheme = (tls, "https") if use_tls else (http, "http")
        host = "other.test" if wrong_host else "guest03.test"
        args = [
            *common,
            "--max-time",
            "5",
            "--resolve",
            f"guest03.test:{port}:127.0.0.1",
            "--header",
            f"Host: {host}",
            "--write-out",
            "\n%{http_code}",
        ]
        credential = f'user = "fixture-owner:{password}"\n'.encode() if owner else None
        if owner:
            args += ["--basic", "--config", "-"]
        result = subprocess.run(
            [*args, f"{scheme}://guest03.test:{port}{path}"],
            input=credential,
            capture_output=True,
            check=True,
        )
        body, _, status = result.stdout.rpartition(b"\n")
        return body, int(status)

    try:
        for _ in range(50):
            if daemon.poll() is not None:
                raise RuntimeError(daemon.stderr.read().decode(errors="replace"))
            try:
                request("/")
                break
            except subprocess.CalledProcessError:
                time.sleep(0.1)
        else:
            raise RuntimeError("Fixture Apache did not start.")
        yield request, curl, cert, tls
    finally:
        if daemon.poll() is None:
            daemon.terminate()
            daemon.wait(timeout=10)
        daemon.stderr.close()
