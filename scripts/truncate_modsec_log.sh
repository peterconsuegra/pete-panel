#!/bin/bash
# Keep only the end of Apache's firewall log (as www-data; no sudo).
# Usage: truncate_modsec_log.sh -n LINES | -c BYTES   (-c wins; default: the last 50000 lines)
set -euo pipefail

unit=lines
number=50000

while getopts "n:c:" option; do
	case "${option}" in
	n) [[ "$unit" == bytes ]] || number=${OPTARG} ;;
	c)
		unit=bytes
		number=${OPTARG}
		;;
	*)
		echo "Usage: $0 -n LINES | -c BYTES" >&2
		exit 64
		;;
	esac
done

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
pete_modsec_log truncate "$unit" "$number"
