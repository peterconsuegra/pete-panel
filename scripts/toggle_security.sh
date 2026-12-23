#!/bin/bash
# Turn ModSecurity on or off: toggle_security.sh -s on|off
# The secret of Apache's endpoint comes in the environment (APACHE_RELOAD_SECRET). -v is only
# read for the start-up script of older Docker stacks (php/pete_install.sh).

while getopts v:s:k: option; do
	case "${option}" in
	v) APACHE_RELOAD_SECRET=${OPTARG} ;; # legacy
	s) sw=${OPTARG} ;;
	k) ;; # legacy
	*) ;;
	esac
done

case "$sw" in
on | off) ;;
*)
	echo "Usage: $0 -s on|off" >&2
	exit 64
	;;
esac

printf 'X-Reload-Secret: %s\n' "$APACHE_RELOAD_SECRET" |
	curl -s -H @- "http://apache/modsecurity-status?sw=$sw"
