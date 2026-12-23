#!/bin/bash
# Make the firewall report: storage/logs/modsec-audit.html from Apache's audit log.
# Usage: print_security_report.sh -b PETE_FOLDER   (as www-data; no sudo)
set -euo pipefail

base_path=""
while getopts "b:" option; do
	case "${option}" in
	b) base_path=${OPTARG} ;;
	*) ;;
	esac
done

if [[ -z "$base_path" ]]; then
	echo "Usage: $0 -b PETE_FOLDER" >&2
	exit 64
fi

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

copy="$base_path/storage/logs/modsec_audit.log"
report="$base_path/storage/logs/modsec-audit.html"
new="$(mktemp "$base_path/storage/logs/modsec-audit.XXXXXX")"
trap 'rm -f -- "$new"' EXIT

rm -f -- "$copy"
pete_modsec_log print >"$copy"

(cd "$base_path/mod_sec_report" && ./mod_sec_report "$copy") >"$new"

chmod 644 "$new"
mv -f -- "$new" "$report"
echo "Done: $report"
