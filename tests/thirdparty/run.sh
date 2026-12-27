#!/bin/bash
# Runs inside the container: run.sh <library>.
set -euo pipefail

library=$1
case $library in
    ddeboer) repository=ddeboer/imap commit=6846518954234cb4872766b2247309cd3dc0e270 ;;
    webklex) repository=Webklex/php-imap commit=5656386a3597dacf93f8887d2016ed3cea2adbb7 ;;
    barbushin) repository=barbushin/php-imap commit=5acd0e9bae014521de2fa199d2079287dcecf1b8 ;;
    *) echo "Unknown library: $library" >&2; exit 2 ;;
esac

quietly() {
    "$@" > /tmp/setup.log 2>&1 || { cat /tmp/setup.log; exit 1; }
}

git init -q /work
cd /work
git fetch -q --depth 1 "https://github.com/$repository.git" "$commit"
git checkout -q FETCH_HEAD

case $library in
    ddeboer)
        export IMAP_SERVER_NAME=dovecot.travis.dev IMAP_SERVER_PORT=993 \
            IMAP_USERNAME=dovecot_travis_testuser IMAP_PASSWORD=dovecot_travis_testpwd \
            IMAP_QUOTAROOT_SUPPORTED=true
        # As on GitHub Actions: the suite skips the step its Dovecot cannot do.
        export CI=true
        quietly sh .github/dovecot_install.sh
        ;;
    webklex)
        echo 'auto_prepend_file=/polyfill/tests/thirdparty/webklex-prepend.php' > /usr/local/etc/php/conf.d/webklex.ini
        export LIVE_MAILBOX=true LIVE_MAILBOX_HOST=mail.example.local LIVE_MAILBOX_PORT=993 \
            LIVE_MAILBOX_ENCRYPTION=ssl LIVE_MAILBOX_USERNAME=root@example.local \
            LIVE_MAILBOX_PASSWORD=foobar LIVE_MAILBOX_QUOTA_SUPPORT=true
        quietly sh .github/docker/dovecot_setup.sh
        ;;
    barbushin)
        # Tools its tests do not use. One of them refuses to install next to a
        # PHP or a package with a known vulnerability.
        composer remove --dev --no-update --quiet \
            friendsofphp/php-cs-fixer maglnet/composer-require-checker nikic/php-parser \
            php-parallel-lint/php-parallel-lint povils/phpmnd psalm/plugin-phpunit \
            roave/security-advisories sebastian/phpcpd
        export PHPIMAP_IMAP_PATH='{localhost:143/imap/notls}INBOX' PHPIMAP_LOGIN=phpimap PHPIMAP_PASSWORD=testpass
        useradd --create-home --shell /bin/false "$PHPIMAP_LOGIN"
        echo "$PHPIMAP_LOGIN:$PHPIMAP_PASSWORD" | chpasswd
        quietly service dovecot start
        ;;
esac

# Installed as a user would, from the checkout: Composer links the directory,
# and "provide" answers for ext-imap.
composer config repositories.polyfill \
    '{"type": "path", "url": "/polyfill", "options": {"symlink": true, "versions": {"fain182/ext-imap-polyfill": "dev-checkout"}}}'
quietly composer require --no-interaction --no-progress fain182/ext-imap-polyfill:dev-checkout

php /polyfill/tests/thirdparty/origin.php

status=0
timeout 900 vendor/bin/phpunit --no-coverage --log-junit /tmp/junit.xml || status=$?

php /polyfill/tests/thirdparty/verdict.php /tmp/junit.xml "/polyfill/tests/thirdparty/$library.excluded" "$status"
