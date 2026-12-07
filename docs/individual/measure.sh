#!/usr/bin/env bash
# Seals one PUBLIC capsule per image through the load balancer and reports, for each image,
# how long "Seal capsule" (POST /capsules) took and whether the capsule stayed public.
#
# Usage:  ./measure.sh http://<alb-dns> <images-dir>
#   Images: *.jpg, *.jpeg, *.png, *.gif in <images-dir>. The capsule title is the file name.
#   Capsules open in about 2 minutes; then open /wall and look which pictures are there.
# Asks for the e-mail and password of an existing TimeCapsule user. Nothing is saved:
# the cookie jar lives in a temp file and is deleted at the end.
set -euo pipefail

BASE="${1:?Usage: $0 http://<alb-dns> <images-dir>}"
DIR="${2:?Usage: $0 http://<alb-dns> <images-dir>}"

read -rp "User e-mail: " EMAIL
read -rsp "Password: " PASSWORD; echo

JAR="$(mktemp)"; trap 'rm -f "$JAR"' EXIT
page() { curl -s -b "$JAR" -c "$JAR" "$BASE$1"; }
token() { page "$1" | sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' | head -1; }

# Log in.
curl -s -o /dev/null -b "$JAR" -c "$JAR" "$BASE/login" \
  --data-urlencode "_token=$(token /login)" \
  --data-urlencode "email=$EMAIL" --data-urlencode "password=$PASSWORD"
unset PASSWORD
[ -n "$(token /capsules/new)" ] || { echo "Login failed"; exit 1; }

OPEN_AT="$(date -u -v+2M +%Y-%m-%dT%H:%M:00.000Z 2>/dev/null || date -u -d '+2 min' +%Y-%m-%dT%H:%M:00.000Z)"
times=()
printf '%-28s %-5s %-8s %s\n' FILE HTTP TIME_S RESULT
for f in "$DIR"/*.jpg "$DIR"/*.jpeg "$DIR"/*.png "$DIR"/*.gif; do
  [ -e "$f" ] || continue
  name="$(basename "$f")"
  out="$(curl -s -o /dev/null -w '%{http_code} %{time_total} %{redirect_url}' -b "$JAR" -c "$JAR" "$BASE/capsules" \
    --form-string "_token=$(token /capsules/new)" \
    --form-string "title=$name" \
    --form-string "message=Moderation test" \
    --form-string "open_at_utc=$OPEN_AT" \
    --form-string "is_public=1" \
    -F "attachment=@$f")"
  read -r code secs url <<<"$out"
  # The flash message is shown once, on the page the seal redirects to.
  if [ -n "$url" ] && curl -s -b "$JAR" -c "$JAR" "$url" | grep -q 'sealed as private'; then
    result=private
  elif [ "$code" = 302 ]; then result=public; else result=error; fi
  printf '%-28s %-5s %-8s %s\n' "$name" "$code" "$secs" "$result"
  if [ "$code" = 302 ]; then times+=("$secs"); fi # only sealed capsules count in the timing
done

printf '%s\n' "${times[@]}" | sort -n | awk '
  { t[NR] = $1; sum += $1 }
  END { m = (NR % 2) ? t[(NR + 1) / 2] : (t[NR / 2] + t[NR / 2 + 1]) / 2
        printf "sealed n=%d  min=%.3f s  median=%.3f s  max=%.3f s  mean=%.3f s\n", NR, t[1], m, t[NR], sum / NR }'
echo "Capsules open at $OPEN_AT. After that open $BASE/wall"
