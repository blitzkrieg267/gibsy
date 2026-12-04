#!/bin/sh
# Copy this library (the master copy lives in the SMS module) byte-for-byte into the LMS plugin.
# Usage: sh sync-to-lms.sh /path/to/moodle/public/local/kreck/kreckbackup
set -e
SRC="$(cd "$(dirname "$0")" && pwd)"; DST="${1:?destination folder required}"
rm -rf "$DST"; mkdir -p "$DST"
cd "$SRC" && tar --exclude=./tests --exclude=./sync-to-lms.sh -cf - . | tar -xf - -C "$DST"
echo "Synced $(find "$DST" -type f | wc -l) files to $DST"
