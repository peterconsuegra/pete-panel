#!/bin/bash
# Open or close phpMyAdmin: toggle_phpmyadmin.sh -v apache -s on|off (Apache is reloaded by the caller)

while getopts v:s:k: option; do
	case "${option}" in
	v) server=${OPTARG} ;;
	s) sw=${OPTARG} ;;
	k) ;; # legacy
	*) ;;
	esac
done

[[ "$server" == "apache" ]] || exit 0

case "$sw" in
on) ln -sfn /etc/apache2/sites-available/phpmyadmin.conf /etc/apache2/sites-enabled/phpmyadmin.conf ;;
off) rm -f /etc/apache2/sites-enabled/phpmyadmin.conf ;;
*)
	echo "Usage: $0 -v apache -s on|off" >&2
	exit 64
	;;
esac
