FROM ubuntu:24.04
RUN apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
    qemu-system-x86 iproute2 netcat-openbsd genisoimage perl php-cli php-sqlite3 php-xml bzip2
WORKDIR /lab
