#!/bin/bash
# Fills an account with the sample mail, then compares the two engines on it
# over IMAP and over POP3: run.sh <server> <IMAP port> <POP3 port> <user>.
# MAKE comes from the Makefile.
set -euo pipefail

server=$1 imap_port=$2 pop3_port=$3 user=$4
password=testpass
run=tests/samples/run

compare() {
    local protocol=$1 port=$2 directory=$run/$server-$1

    echo "== $server, $protocol"
    mkdir -p "$directory"
    cat > "$directory/account" <<ACCOUNT
REALMAIL_SERVER = "{127.0.0.1:$port/$protocol/notls}"
REALMAIL_USER = "$user"
REALMAIL_PASSWORD = "$password"
ACCOUNT
    $MAKE --no-print-directory realmail REALMAIL_ACCOUNT="$directory/account" REALMAIL_DIR="$directory"
}

php tests/samples/seed.php $run/mail "$server" "$imap_port" "$user" "$password"

status=0
compare imap "$imap_port" || status=1
compare pop3 "$pop3_port" || status=1
exit $status
