#!/bin/bash
# Pack a WordPress site into Pete/backups/PROJECT_NAME/FILE_NAME.
# The SQL dump is already in operations/backups/PROJECT_NAME/massive_file/query.sql (Site::create_backup).
# Exits 1 when the archive could not be made.

while getopts n:p:r:q:m:v:w:u:d:s:b:f:k: option; do
	case "${option}" in
	n) project_name=${OPTARG} ;;
	r) route=${OPTARG} ;;
	q) base_path=${OPTARG} ;;
	u) site_url=${OPTARG} ;;
	d) site_id=${OPTARG} ;;
	f) file_name=${OPTARG} ;;
	k) debug=${OPTARG} ;;
	*) ;;
	esac
done

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
pete_require_site "$route" "$project_name"
if [[ -z "$base_path" || -z "$file_name" || "$file_name" == */* ]]; then
	echo "Wrong backup file name: '$file_name'" >&2
	exit 64
fi

if [[ "$debug" == "active" ]]; then
	echo "project_name: $project_name"
	echo "route: $route"
	echo "site_url: $site_url"
	echo "site_id: $site_id"
	echo "file_name: $file_name"
	echo "base_path: $base_path"
fi

echo "Compressing your site..."

site_dir="$route/$project_name"
work="$base_path/operations/backups/$project_name"
destination="$base_path/backups/$project_name"

fail() {
	echo "$1" >&2
	rm -rf -- "${work:?}"
	exit 1
}

table_prefix=$(grep "^\$table_prefix" "$site_dir/wp-config.php" | awk -F"'" '{print $2}')

mkdir -p "$work/massive_file" "$destination" || fail "Could not create the backup folders."

echo "domain: '$site_url'
platform: 'WordPress'
prefix: '$table_prefix'
" >"$work/massive_file/config.txt" || fail "Could not write in $work."

# Left by an interrupted backup: cp would put the site inside it.
rm -rf -- "$work/massive_file/filem"

# On a live site a cache file may vanish while it is copied: that is not a failed backup.
# A full disk is.
if ! copy_errors=$(cp -a -- "$site_dir" "$work/massive_file/filem" 2>&1); then
	echo "$copy_errors" | tail -n 20
	if [[ "$copy_errors" == *"No space left"* || "$copy_errors" == *"quota exceeded"* || ! -d "$work/massive_file/filem" ]]; then
		fail "The site's files could not be copied."
	fi
	echo "Some files changed or could not be read while copying; the rest are in the backup."
fi

chmod -R 755 "$work/massive_file"
(cd "$work" && tar czf massive_file.tar.gz massive_file) || fail "The archive could not be created (is the disk full?)."
mv -f -- "$work/massive_file.tar.gz" "$destination/$file_name" || fail "The archive could not be saved."

echo "Compression complete..."
rm -rf -- "${work:?}"
