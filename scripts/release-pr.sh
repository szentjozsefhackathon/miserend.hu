#!/usr/bin/env bash
# Nyitva tartja a kiadás-PR-t (master → production), és a leírásában vezeti, mi megy ki
# vele és melyikhez kell kézi migráció.
#
# Csak PR-t nyit és leírást ír. Nem olvaszt be, nem ad ki, és migrációt sem futtat.
#
# Kipróbálás írás nélkül:
#   GH_REPO=szentjozsefhackathon/miserend.hu bash scripts/release-pr.sh --dry-run
set -euo pipefail

START='<!-- kiadas-pr:kezdet -->'
END='<!-- kiadas-pr:veg -->'
MIGRATIONS='docker/mysql/migrations/'

# Commitonként egy sor: hash, tab, a masterbe olvasztott PR-ek száma vesszővel.
# shellcheck disable=SC2016 # a $-os nevek a GraphQL változói
commits="$(gh api graphql --paginate -F owner='{owner}' -F name='{repo}' -f query='
  query($owner: String!, $name: String!, $endCursor: String) {
    repository(owner: $owner, name: $name) {
      ref(qualifiedName: "refs/heads/production") {
        compare(headRef: "master") {
          commits(first: 100, after: $endCursor) {
            pageInfo { hasNextPage endCursor }
            nodes { oid associatedPullRequests(first: 10) { nodes { number state baseRefName } } }
          }
        }
      }
    }
  }' --jq '.data.repository.ref.compare.commits.nodes[] | [.oid, ([.associatedPullRequests.nodes[]
    | select(.state == "MERGED" and .baseRefName == "master") | .number | tostring] | join(","))] | @tsv')"

if [ -z "$commits" ]; then
  echo "✅ Nincs kiadatlan commit a masteren, nem kell kiadás-PR."
  exit 0
fi

prs="$(cut -f2 <<<"$commits" | tr ',' '\n' | sed '/^$/d' | sort -un)"
direct="$(awk -F'\t' '$2 == "" { print $1 }' <<<"$commits")"

# A listaelem vége, ha a változáshoz migráció tartozik. $1: a fájllista API-útja, $2: a jq-útja.
migration_note() {
  local files
  files="$(gh api --paginate "$1" --jq "$2 | select(.status != \"removed\") | .filename
    | select(startswith(\"$MIGRATIONS\")) | \"\`\" + ltrimstr(\"$MIGRATIONS\") + \"\`\"")"
  [ -z "$files" ] || printf ' – ⚠️ **migráció:** %s' "$(paste -sd' ' <<<"$files")"
}

# A számból a GitHub a listában magától kiírja a PR címét és állapotát.
list=''
for pr in $prs; do
  note="$(migration_note "repos/{owner}/{repo}/pulls/$pr/files" '.[]')"
  list+="- #$pr$note"$'\n'
done
for sha in $direct; do
  note="$(migration_note "repos/{owner}/{repo}/commits/$sha" '.files[]')"
  list+="- $sha (PR nélkül)$note"$'\n'
done

if [[ "$list" == *'**migráció:**'* ]]; then
  # shellcheck disable=SC2016 # a fordított aposztróf itt Markdown
  migration='A ⚠️ jelű változáshoz kézi migráció tartozik. Hogy mikor és hogyan kell futtatni, a PR-jében és a `docs/deploy-lepesek.md`-ben áll.'
else
  migration='Migrációs fájl nincs benne.'
fi

block="$START
## Mi megy ki ezzel a kiadással

$list
$migration

Aki megnézte a stagingen, írja ide hozzászólásban, hogy mehet.

<sub>Ezt a részt a \`scripts/release-pr.sh\` írja, és minden master-push után frissíti. Ami fölötte vagy alatta áll, ahhoz nem nyúl.</sub>
$END"

# A forkból nyitott, szintén master nevű ág PR-je nem számít.
open="$(gh pr list --base production --head master --state open --json number,body,isCrossRepository \
  --jq '[.[] | select(.isCrossRepository | not)][0] // empty')"

if [ -z "$open" ]; then
  body="$block"
else
  number="$(jq -r .number <<<"$open")"
  # A két jel közötti rész cserélődik. Ha még nincsenek ott (kézzel nyitott PR), a végére kerül.
  body="$(jq -r --arg block "$block" --arg start "$START" --arg end "$END" '
    (.body // "") as $old | ($old | split($start)) as $parts | ($parts[1:] | join($start)) as $rest
    | if ($parts | length) > 1 and ($rest | contains($end))
      then $parts[0] + $block + ($rest | split($end) | .[1:] | join($end))
      elif $old == "" then $block
      else $old + "\n\n" + $block end' <<<"$open")"
fi

if [ "${1:-}" = '--dry-run' ]; then
  if [ -n "$open" ]; then
    echo "▶ Próba, nem írok semmit. A #$number új leírása ez lenne:"
  else
    echo "▶ Próba, nem írok semmit. Új PR nyílna ezzel a leírással:"
  fi
  printf '%s\n' "$body"
  exit 0
fi

if [ -n "$open" ]; then
  if [ "$body" = "$(jq -r '.body // ""' <<<"$open")" ]; then
    echo "✅ A #$number leírása naprakész."
    exit 0
  fi
  gh api -X PATCH "repos/{owner}/{repo}/pulls/$number" -f body="$body" --jq '"✅ Frissítettem: " + .html_url'
  exit 0
fi

if ! gh api -X POST 'repos/{owner}/{repo}/pulls' -f title='Kiadás: master → production' \
     -f head=master -f base=production -f body="$body" --jq '"✅ Megnyitottam: " + .html_url'; then
  echo '::error::A kiadás-PR-t nem sikerült megnyitni. Ha a fenti válasz szerint a GitHub Actions nem nyithat PR-t: Settings → Actions → General → „Allow GitHub Actions to create and approve pull requests”.'
  exit 1
fi
