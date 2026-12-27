#!/bin/bash
# Downloads the sample mail of other mail libraries into <directory>, one
# subdirectory per library: fetch.sh <directory>. A library already there at
# its pinned commit is not downloaded again.
set -euo pipefail

root=$1

fetch() {
    local repository=$1 commit=$2 path=$3 directory=$root/${1##*/}

    git init -q "$directory"

    if [ "$(git -C "$directory" rev-parse --verify -q HEAD)" = "$commit" ]; then
        return
    fi

    git -C "$directory" config remote.origin.url "https://github.com/$repository.git"
    git -C "$directory" sparse-checkout set --no-cone "/$path/"
    git -C "$directory" fetch -q --depth 1 --filter=blob:none origin "$commit"
    git -C "$directory" checkout -q FETCH_HEAD
}

fetch python/cpython 70b1dbcd5e5b1abc824a466d3f9e05daab3dfefc Lib/test/test_email/data
fetch zbateson/mail-mime-parser 19fe2c11fd257856bc8042bf056eab2525fdb34e tests/_data/emails
fetch mikel/mail d645d7b5b7d03218b0bc8971ef041c991a63f5f7 spec/fixtures/emails
fetch nodemailer/mailparser f678239c0c9d39e077414a02b43d13708a09bf5b test/fixtures
fetch php-mime-mail-parser/php-mime-mail-parser 6197d7d9fe90a23917e1f0dacc923b6615dc73fb tests/mails
fetch Webklex/php-imap 5656386a3597dacf93f8887d2016ed3cea2adbb7 tests/messages
