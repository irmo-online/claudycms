#!/usr/bin/env bash
# Legt .github/download/htaccess als .htaccess auf download.claudycms.eu ab.
#
# Eine fremde .htaccess wird nicht überschrieben. Geht nach dem Upload etwas
# schief, kommt der vorige Stand zurück, damit der Download nie ausfällt.
#
# Erwartet DL_FTP_SERVER, DL_FTP_USER und DL_FTP_PASSWORD.
set -euo pipefail

dir="$(cd "$(dirname "$0")" && pwd)"
new="$dir/htaccess"
old="$(mktemp)"
url='https://download.claudycms.eu/claudycms.zip'
remote="ftp://${DL_FTP_SERVER}/.htaccess"

ftp() { curl --silent --show-error --ssl-reqd --user "${DL_FTP_USER}:${DL_FTP_PASSWORD}" "$@"; }
header_ok() { curl --silent --fail --head "$url" | tr -d '\r' | grep -i '^cache-control:.*no-cache' > /dev/null; }

# 78 heißt bei curl: Die Datei gibt es auf dem Server nicht. Jeder andere
# Fehler ist ein echter, dann wird nichts hochgeladen.
had_old=1
ftp --output "$old" "$remote" || {
    status=$?
    if [ "$status" -ne 78 ]; then
        echo "::error::Vorhandene .htaccess ließ sich nicht lesen (curl $status), nichts geändert."
        exit 1
    fi
    had_old=0
}
if [ "$had_old" -eq 1 ] && ! grep -q '\.github/download/htaccess' "$old"; then
    echo "::error::Auf dem Server liegt eine fremde .htaccess, nichts geändert. Bitte von Hand zusammenführen."
    exit 1
fi

ftp -T "$new" "$remote"
sleep "${CHECK_DELAY:-3}"
if header_ok; then
    echo "$url sendet Cache-Control: no-cache"
    exit 0
fi

if [ "$had_old" -eq 1 ]; then
    ftp -T "$old" "$remote"
else
    ftp --output /dev/null --quote 'DELE .htaccess' "ftp://${DL_FTP_SERVER}/"
fi
echo "::error::$url sendet den Header nicht oder antwortet mit einem Fehler. Der vorige Stand ist wiederhergestellt."
exit 1
