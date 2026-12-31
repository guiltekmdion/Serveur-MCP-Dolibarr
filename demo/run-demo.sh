#!/usr/bin/env bash
# Démo MCP : initialize -> tools/list -> tools/call thirdparty_list
set -euo pipefail

ENDPOINT="${ENDPOINT:-http://localhost:8080/custom/mcpserver/mcp/server.php}"
KEY="${KEY:-demo-mcp-key-123}"
HDR=(-H "DOLAPIKEY: $KEY" -H "Content-Type: application/json" -H "Accept: application/json, text/event-stream")

echo "== initialize =="
INIT_HEADERS="$(mktemp)"
trap 'rm -f "$INIT_HEADERS"' EXIT
curl -fsS -D "$INIT_HEADERS" "${HDR[@]}" -X POST "$ENDPOINT" -d '{
  "jsonrpc":"2.0","id":1,"method":"initialize",
  "params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"demo","version":"1.0"}}
}'
echo
SID="$(grep -i '^mcp-session-id:' "$INIT_HEADERS" | awk '{print $2}' | tr -d '\r' || true)"
echo "session=$SID"
[ -n "$SID" ] || { echo "Session MCP absente" >&2; exit 1; }
SIDHDR=(-H "Mcp-Session-Id: $SID" -H "MCP-Protocol-Version: 2025-11-25")

echo "== notifications/initialized =="
curl -fsS "${HDR[@]}" "${SIDHDR[@]}" -X POST "$ENDPOINT" -d '{"jsonrpc":"2.0","method":"notifications/initialized"}'
echo

echo "== tools/list =="
curl -fsS "${HDR[@]}" "${SIDHDR[@]}" -X POST "$ENDPOINT" -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
echo

echo "== tools/call thirdparty_list =="
curl -fsS "${HDR[@]}" "${SIDHDR[@]}" -X POST "$ENDPOINT" -d '{
  "jsonrpc":"2.0","id":3,"method":"tools/call",
  "params":{"name":"thirdparty_list","arguments":{"limit":5}}
}'
echo

echo "== tools/list sans session (2026-07-28) =="
curl -fsS "${HDR[@]}" -H "MCP-Protocol-Version: 2026-07-28" -H "Mcp-Method: tools/list" "$ENDPOINT" -d '{
  "jsonrpc":"2.0","id":4,"method":"tools/list",
  "params":{"_meta":{
    "io.modelcontextprotocol/protocolVersion":"2026-07-28",
    "io.modelcontextprotocol/clientCapabilities":{}
  }}
}'
echo
