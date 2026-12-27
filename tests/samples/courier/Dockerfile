FROM debian:bookworm-slim

RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends courier-imap courier-pop \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home samples \
    && echo samples:testpass | chpasswd \
    && su samples -c 'maildirmake.courier ~/Maildir'

CMD service courier-authdaemon start && service courier-imap start && service courier-pop start && exec sleep infinity
