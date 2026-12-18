#!/usr/bin/env bash
# End-to-end test of the running stack: browser path -> nginx -> PHP gateway -> Flask ML service.
#   BASE_URL=http://localhost:4200 bash scripts/e2e_test.sh      (Docker Compose)
#   BASE_URL=http://127.0.0.1:8000 CHECK_UI=0 bash scripts/e2e_test.sh   (php -S without nginx)
set -euo pipefail

BASE_URL="${BASE_URL:-http://localhost:4200}"
CHECK_UI="${CHECK_UI:-1}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PAYLOAD="$ROOT/backend/test_payload.json"
CURL=(curl -s --noproxy '*' --max-time 60)
failures=0

pass() { echo "  PASS  $1"; }
fail() { echo "  FAIL  $1"; failures=$((failures + 1)); }
json() { python3 -c "import json,sys; d=json.load(sys.stdin); print($1)"; }

echo "E2E tests against $BASE_URL"

if [[ "$CHECK_UI" == "1" ]]; then
  if "${CURL[@]}" "$BASE_URL/" | grep -q '<app-root'; then pass "Angular UI is served by nginx"; else fail "Angular UI is served by nginx"; fi
fi

health="$("${CURL[@]}" "$BASE_URL/api/health")"
[[ "$(echo "$health" | json "d['status']")" == "ok" ]] && pass "gateway health is ok" || fail "gateway health is ok"
[[ "$(echo "$health" | json "d['ml_service']['model_version']")" == "2.0" ]] \
  && pass "gateway reaches ML service (model v2.0)" || fail "gateway reaches ML service (model v2.0)"

result="$("${CURL[@]}" -X POST "$BASE_URL/api/predict" -H 'Content-Type: application/json' --data-binary "@$PAYLOAD")"
[[ "$(echo "$result" | json "d['prediction']")" == "attack" ]] \
  && pass "sample record is predicted as attack" || fail "sample record is predicted as attack: $result"
[[ "$(echo "$result" | json "'novelty' in d and 'gateway' in d")" == "True" ]] \
  && pass "response has novelty score and gateway metadata" || fail "response has novelty score and gateway metadata"

code="$("${CURL[@]}" -o /dev/null -w '%{http_code}' -X POST "$BASE_URL/api/predict" -H 'Content-Type: application/json' -d '{"duration": 0}')"
[[ "$code" == "400" ]] && pass "incomplete record is rejected with 400" || fail "incomplete record is rejected with 400 (got $code)"

code="$("${CURL[@]}" -o /dev/null -w '%{http_code}' -X POST "$BASE_URL/api/predict" -H 'Content-Type: application/json' -d 'not-json')"
[[ "$code" == "400" ]] && pass "invalid JSON is rejected with 400" || fail "invalid JSON is rejected with 400 (got $code)"

headers="$("${CURL[@]}" -i -X OPTIONS "$BASE_URL/api/predict" -H 'Origin: http://example.com' -H 'Access-Control-Request-Method: POST')"
if echo "$headers" | grep -q ' 204' && echo "$headers" | grep -qi 'access-control-allow-methods: .*POST'; then
  pass "CORS preflight allows POST"; else fail "CORS preflight allows POST"; fi

count="$("${CURL[@]}" "$BASE_URL/api/history?limit=5" | json "d['count']")"
[[ "$count" -ge 1 ]] && pass "prediction is logged in the history ($count)" || fail "prediction is logged in the history"

echo
if [[ "$failures" -eq 0 ]]; then echo "E2E: all checks passed"; else echo "E2E: $failures check(s) failed"; exit 1; fi
