#!/bin/bash
# Delete a WordPress site's folder and its Apache files.
# Usage: delete.sh -n PROJECT_NAME -r WEB_ROOT

while getopts n:r: option; do
	case "${option}" in
	n) project_name=${OPTARG} ;;
	r) route=${OPTARG} ;;
	*) exit 64 ;;
	esac
done

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
pete_require_site "$route" "$project_name"

rm -rf -- "${route:?}/${project_name:?}" || exit 1

rm -f -- "/etc/apache2/sites-enabled/$project_name.conf" \
	"/etc/apache2/sites-enabled/$project_name-le-ssl.conf" \
	"/etc/apache2/sites-available/$project_name.conf" \
	"/etc/apache2/sites-available/$project_name-le-ssl.conf" || exit 1

(cd /var/www/html/Pete && php artisan opcache:refresh) || true
