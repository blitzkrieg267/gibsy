KRECK RESTORE KIT
=================

What you need
  1. The encrypted backup file(s)  — names end in  .kbk   (from History & downloads, your NAS or your cloud storage)
  2. Your RECOVERY KEY file        — kreck-recovery-key.pem, downloaded once when encryption was switched on
  3. A computer you trust. Nothing in this kit sends data anywhere.

A KRECK snapshot is these files (all encrypted individually):
  kreck-<site>-<date>-<time>-jN.manifest.json   (may be plain) lists every part with its SHA-256
  ...-db.sql.gz.kbk       the database dump
  ...-files-<name>.tar.gz.kbk   uploaded files (if the job included them)

STEP 1 — decrypt (choose ONE way)
  A. Easiest, any size up to ~1 GB:  open  kreck-decrypt.html  in Chrome, Edge or Firefox.
     Choose the .kbk file, choose your recovery key file, press Decrypt, save the result. Works offline.
  B. Any size, command line, needs PHP:   php kreck-decrypt.php  backup.sql.gz.kbk  kreck-recovery-key.pem  backup.sql.gz
  C. No PHP — plain OpenSSL (Linux / macOS / Git Bash). File layout:
       bytes 0-7    "KRECKBK1"
       bytes 8-9    L = length of the wrapped key (big-endian)
       next L bytes wrapped key  (RSA-OAEP/SHA-1 of  encKey[32] + macKey[32])
       next 16      AES IV
       ...          AES-256-CBC ciphertext (PKCS#7)
       last 32      HMAC-SHA256 over everything before it, using macKey
     Commands:
       F=backup.sql.gz.kbk
       L=$(od -An -tu1 -j8 -N2 "$F" | awk '{print $1*256+$2}')
       dd if="$F" of=wrapped.bin bs=1 skip=10 count=$L 2>/dev/null
       dd if="$F" of=iv.bin bs=1 skip=$((10+L)) count=16 2>/dev/null
       openssl pkeyutl -decrypt -inkey kreck-recovery-key.pem -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha1 -in wrapped.bin -out keys.bin
       ENC=$(head -c32 keys.bin | od -An -tx1 | tr -d ' \n');  MAC=$(tail -c32 keys.bin | od -An -tx1 | tr -d ' \n')
       SZ=$(wc -c < "$F"); HL=$((10+L+16))
       # verify first:
       head -c $((SZ-32)) "$F" | openssl dgst -sha256 -mac HMAC -macopt hexkey:$MAC     # must equal the last 32 bytes, as hex:
       tail -c32 "$F" | od -An -tx1 | tr -d ' \n'
       # decrypt:
       tail -c +$((HL+1)) "$F" | head -c $((SZ-HL-32)) | openssl enc -d -aes-256-cbc -K $ENC -iv $(od -An -tx1 iv.bin | tr -d ' \n') -out backup.sql.gz

STEP 2 — check
  Run  sha256sum backup.sql.gz  and compare with the value for that part in the manifest.json.

STEP 3 — restore the database (take a fresh backup of the broken system first if you can)
  MySQL / MariaDB:
     gunzip -c backup.sql.gz | mysql -u USER -p DATABASE_NAME
  PostgreSQL (Moodle):
     gunzip -c backup.sql.gz | psql -U USER DATABASE_NAME
  Create an empty database first if the server is new. Use the same or a newer database version.

STEP 4 — restore files
     tar -xzf  files-xxxx.tar.gz  -C /path/to/the/folder     (or unzip for .zip)
  The manifest names each folder. Then fix ownership, e.g.  chown -R www-data:www-data <folder>

STEP 5 — restore the application
  Install the same KRECK/Gibbon/Moodle version, point its config file at the restored database and folders, then log in.
  SMS (Gibbon): config.php + uploads/.  LMS (Moodle): config.php, the database, and the moodledata folder.
  Application code and config.php are NOT in the snapshot — keep your own copy of config.php, stored securely.

IF YOU LOST THE RECOVERY KEY
  Encrypted copies cannot be opened by anyone — not KRECK, not your cloud provider. That is what makes them safe.
  Switch encryption on again with a new key so future copies are recoverable, and keep copies of the key in two safe places.
