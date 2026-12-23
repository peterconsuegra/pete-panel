#!/bin/bash
# Open or close the server status pages: toggle_server_status.sh -v apache -s on|off -b PETE_FOLDER

while getopts v:s:b:k: option; do
	case "${option}" in
	v) server=${OPTARG} ;;
	s) sw=${OPTARG} ;;
	b) base_path=${OPTARG} ;;
	k) ;; # legacy
	*) ;;
	esac
done

[[ "$server" == "apache" ]] || exit 0

case "$sw" in
on) template=pete_htaccess_serverstatus.txt ;;
off) template=pete_htaccess.txt ;;
*)
	echo "Usage: $0 -v apache -s on|off -b PETE_FOLDER" >&2
	exit 64
	;;
esac

cp -f -- "$base_path/templates/$template" "$base_path/public/.htaccess"
