#!/bin/sh
# The fake router of tests/container/run.sh: whatever the SSH client asks, it gets one of two captured
# answers or an error. Every command received is written in /tmp/commands, for the test to read.
echo "$SSH_ORIGINAL_COMMAND" >> /tmp/commands
case "$SSH_ORIGINAL_COMMAND" in
    "show bgp summary | display json") cat /fixtures/bgp-summary.json ;;
    "show route 8.8.8.8 table inet.0 detail | display json") cat /fixtures/r4-google.json ;;
    "show bgp summary") echo "fake router: 2 groups, 2 peers" ;;
    *) echo "error: syntax error, expecting <command>."; exit 1 ;;
esac
