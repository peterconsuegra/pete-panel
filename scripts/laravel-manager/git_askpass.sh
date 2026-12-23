#!/bin/sh
# Git asks this program for the login of a private https repository (GIT_ASKPASS).
# It answers only for the repository's own host, not for one it may redirect to.
# The login comes from create_laravel.sh's environment: PETE_GIT_HOST, _USERNAME, _PASSWORD.

case "$1" in
*"//$PETE_GIT_HOST'"* | *"@$PETE_GIT_HOST'"*) ;;
*) exit 1 ;;
esac

case "$1" in
Username*) printf '%s\n' "$PETE_GIT_USERNAME" ;;
*) printf '%s\n' "$PETE_GIT_PASSWORD" ;;
esac
