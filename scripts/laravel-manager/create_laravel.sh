#!/bin/bash
# Create (-c New) or import (-c Import) a Laravel app in WEB_ROOT/PROJECT_NAME.
#
# Secrets come in the environment, never as arguments (the process list shows those):
#   PETE_SITE_DB_PASSWORD                      password of the app's database user
#   PETE_GIT_USERNAME, PETE_GIT_PASSWORD  login of a private https repository (optional)
#   PETE_GIT_REMOTE                       that repository's URL with its login, kept as the
#                                         remote so that "git pull" works later
#
# Exit codes: 0 done
#             11 the source could not be fetched; nothing is left behind
#             12 Composer failed; the files stay, the output says why
#             64 wrong arguments, or the folder is already in use

while getopts r:m:b:g:e:n:c:o:k:q:y: option; do
	case "${option}" in
	r) route=${OPTARG} ;;
	m) logs_route=${OPTARG} ;;
	b) git_branch=${OPTARG} ;;
	g) git_url=${OPTARG} ;;
	e) git_host=${OPTARG} ;;
	n) project_name=${OPTARG} ;;
	c) action_name=${OPTARG} ;;
	o) laravel_version=${OPTARG} ;;
	k) debug=${OPTARG} ;;
	q) db_name=${OPTARG} ;;
	y) db_user=${OPTARG} ;;
	*) exit 64 ;;
	esac
done

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$here/../lib.sh"
pete_require_site "$route" "$project_name"

project_route="$route/$project_name"
status=0

if [[ $debug == "active" ]]; then
	echo "project_route: $project_route"
	echo "logs_route: $logs_route"
	echo "action_name: $action_name"
	echo "laravel_version: $laravel_version"
	echo "git: $git_url ($git_branch)"
	echo "database: $db_name ($db_user)"
fi

if [[ -n "$(ls -A "$project_route" 2>/dev/null)" ]]; then
	echo "The folder $project_route already exists and is not empty." >&2
	exit 64
fi
mkdir -p "$project_route" && cd "$project_route" || exit 64

# Fetching failed: leave no half-made site behind.
source_failed() {
	cd "$route" && rm -rf -- "${route:?}/${project_name:?}"
	exit 11
}

# Composer runs the app's own scripts (Laravel 11+ skeletons run "artisan migrate"
# after create-project). Run it, and artisan, without the panel's environment, or the
# panel's DB_* and APP_KEY reach the app and it acts on the panel's database.
clean_env=(env -i PATH="$PATH" HOME="$HOME" COMPOSER_HOME="$COMPOSER_HOME" COMPOSER_CACHE_DIR="$COMPOSER_CACHE_DIR")

if [[ $action_name == "New" ]]; then
	echo "composer create-project laravel/laravel=$laravel_version . --prefer-dist"
	if ! "${clean_env[@]}" composer create-project "laravel/laravel=$laravel_version" . --prefer-dist 2>&1; then
		# Laravel's own post-install steps may fail with the framework installed: that is usable.
		[[ -f artisan && -f vendor/autoload.php ]] || source_failed
		status=12
	fi

elif [[ $action_name == "Import" ]]; then
	echo "git clone -b $git_branch -- $git_url ."
	(
		export GIT_TERMINAL_PROMPT=0 GIT_ALLOW_PROTOCOL=https:ssh
		if [[ -n $PETE_GIT_USERNAME ]]; then
			export GIT_ASKPASS="$here/git_askpass.sh" PETE_GIT_HOST="$git_host"
		fi
		git clone -b "$git_branch" -- "$git_url" . 2>&1
	) || source_failed

	if [[ -n $PETE_GIT_REMOTE ]]; then
		config="$(<.git/config)"
		printf '%s\n' "${config//"$git_url"/"$PETE_GIT_REMOTE"}" >.git/config
	fi

	# Without a committed composer.lock, Composer picks the versions here: keep the
	# PHP version check so they run on this PHP (ignoring it pulls Symfony 8 into a
	# Laravel 13 app, which needs PHP 8.4). A committed lock installs as before.
	if [[ -f composer.lock ]]; then
		platform_flags=(--ignore-platform-reqs)
	else
		platform_flags=("--ignore-platform-req=ext-*")
	fi
	echo "composer install ${platform_flags[*]}"
	"${clean_env[@]}" composer install "${platform_flags[@]}" 2>&1 || status=12

	# wpml error patch (only where the folder name matches, e.g. macOS)
	helpers="$project_route/vendor/laravel/framework/src/illuminate/Foundation"
	if [[ -d $helpers ]]; then
		cp -f "$here/../../templates/helpers.php" "$helpers/helpers.php"
	fi

else
	echo "Unknown action: $action_name" >&2
	exit 64
fi

rm -rf -- "$project_route/.env"
cat >"$project_route/.env" <<ENV

APP_ENV=local
APP_DEBUG=true

CACHE_DRIVER=file
SESSION_DRIVER=file
QUEUE_DRIVER=sync

MAIL_DRIVER=smtp
MAIL_HOST=mailtrap.io
MAIL_PORT=2525
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_ENCRYPTION=null

DB_CONNECTION=mysql
DB_HOST=db
DB_PORT=3306
DB_DATABASE=$db_name
DB_USERNAME=$db_user
DB_PASSWORD=$PETE_SITE_DB_PASSWORD

ENV

mkdir -p "$logs_route/$project_name"
touch "$logs_route/$project_name/error.log" "$logs_route/$project_name/access.log"

find "$project_route" -type f -exec chmod 644 {} +
find "$project_route" -type d -exec chmod 755 {} +
chmod -R ug+rwx storage bootstrap/cache

"${clean_env[@]}" php artisan config:clear >/dev/null 2>&1

echo "Creating the app key"
app_key="$("${clean_env[@]}" php artisan key:generate --show 2>/dev/null | grep -oE 'base64:[A-Za-z0-9+/=]+' | tail -n 1)"
if [[ -z $app_key ]]; then
	app_key="$(php -r 'echo "base64:", base64_encode(random_bytes(32));')"
fi
echo "APP_KEY=$app_key" >>"$project_route/.env"

echo "php artisan migrate"
if ! "${clean_env[@]}" php artisan migrate --no-interaction 2>&1; then
	echo "The migrations did not finish. Check the app and run them again: php artisan migrate"
fi

exit $status
