#!/usr/bin/env bash
# supervisord event listener (ROLE=api): when nginx or php-fpm enters FATAL (it could not be
# restarted), stop supervisord so the container exits and ECS replaces the task, instead of
# leaving a task that answers 502 behind the load balancer.
# Protocol: http://supervisord.org/events.html (READY, header line, payload of len bytes, RESULT).
set -uo pipefail

while true; do
  printf 'READY\n'
  IFS= read -r header || exit 0
  len="${header##*len:}"
  len="${len%% *}"
  payload=''
  if [ "${len:-0}" -gt 0 ]; then
    IFS= read -r -N "$len" payload || true
  fi
  name="${payload#*processname:}"
  name="${name%% *}"
  printf 'bafo-supervisor-watchdog: %s entered FATAL, stopping the container\n' "$name" >&2
  kill -TERM "$PPID" 2>/dev/null || true
  printf 'RESULT 2\nOK'
done
