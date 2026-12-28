#!/usr/bin/env bash
# Checks the promises through a running server. Usage: scripts/smoke.sh [host:port]
# Needs bash, curl, jq and sha256sum, and a worker must be running. CI runs it against the Docker stack.
set -euo pipefail

host="${1:-127.0.0.1:8306}"
api="http://$host/api"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

tus() { # method, URL, more curl options
  curl -sS --max-time 120 -X "$1" "$2" -H 'Tus-Resumable: 1.0.0' "${@:3}"
}
create() { # length, metadata
  tus POST "$api/uploads" -D - -o "$work/answer" -H "Upload-Length: $1" -H "Upload-Metadata: $2" | tr -d '\r' | sed -n 's/^location: *//Ip'
}
append() { # URL, offset, file: prints the status
  tus PATCH "$1" -o "$work/answer" -w '%{http_code}' -H 'Content-Type: application/offset+octet-stream' -H "Upload-Offset: $2" --data-binary "@$3"
}
offset() { tus HEAD "$1" -I | tr -d '\r' | sed -n 's/^upload-offset: *//Ip'; }
hash_of() { sha256sum < "$1" | cut -d ' ' -f 1; }
expect() { # description, expected, actual
  if [ "$2" != "$3" ]; then echo "FAILED: $1: expected '$2', got '$3'"; exit 1; fi
  echo "ok: $1"
}

head -c 3000000 /dev/urandom > "$work/file"
sha=$(hash_of "$work/file")
path=$(create 3000000 "filename $(printf smoke.bin | base64),sha256 $(printf %s "$sha" | base64 -w 0)")
url="http://$host$path"

# A request that announces three million bytes and breaks after one million and one.
exec 3<> "/dev/tcp/${host%:*}/${host##*:}"
printf 'PATCH %s HTTP/1.1\r\nHost: smoke\r\nTus-Resumable: 1.0.0\r\nContent-Type: application/offset+octet-stream\r\nUpload-Offset: 0\r\nContent-Length: 3000000\r\n\r\n' "$path" >&3
head -c 1000001 "$work/file" >&3
exec 3>&-
for _ in $(seq 100); do
  [ "$(offset "$url")" = 1000001 ] && break
  sleep 0.1
done
expect "a request that breaks keeps every byte that arrived" 1000001 "$(offset "$url")"
expect "the file is not finished" open "$(curl -fsS "$url" | jq -r .state)"
expect "and cannot be downloaded" 409 "$(curl -sS -o "$work/answer" -w '%{http_code}' "$url/content")"
expect "a wrong offset is a conflict" 409 "$(append "$url" 1000000 "$work/file")"

tail -c +1000002 "$work/file" > "$work/rest"
expect "the rest is accepted" 204 "$(append "$url" 1000001 "$work/rest")"
expect "the server has the same file" "$sha" "$(curl -fsS "$url" | jq -r .sha256)"
curl -fsS "$url/content" -o "$work/back"
expect "and gives it back" "$sha" "$(hash_of "$work/back")"
: > "$work/nothing"
expect "a lost answer can be asked for again" 204 "$(append "$url" 3000000 "$work/nothing")"

told() { curl -fsS "$api/files" | jq "[.files[] | select(.sha256 == \"$sha\")] | length"; }
for _ in $(seq 120); do
  [ "$(told)" != 0 ] && break
  sleep 0.5
done
expect "the application was told once" 1 "$(told)"

wrong="http://$host$(create 5 "sha256 $(printf %s "$sha" | base64 -w 0)")"
printf hello > "$work/hello"
expect "a file that is not what was announced is refused" 460 "$(append "$wrong" 0 "$work/hello")"
expect "and gone" 410 "$(tus HEAD "$wrong" -I -o "$work/answer" -w '%{http_code}')"
