#!/bin/sh
# Lab only, run as root inside the disposable web container: a throwaway CA, trusted by this container alone, and
# HTTPS for the local checksum source. The name of the former public fallback resolves here too, so that any request
# to it shows up in the log.
set -eu
d=/tmp/pnptc-tls
mkdir -p "$d"
cd "$d"
new_key() { openssl req -newkey rsa:2048 -nodes -days 2 "$@" 2>/dev/null; }
new_key -x509 -subj "/CN=pnptc lab CA" -keyout ca.key -out ca.crt
new_key -subj "/CN=sums.test" -keyout sums.key -out sums.csr
printf 'subjectAltName=DNS:sums.test,DNS:getpanopticon.com\nbasicConstraints=CA:FALSE\n' > ext
openssl x509 -req -in sums.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 2 -extfile ext -out sums.crt 2>/dev/null
# Self signed and not trusted.
new_key -x509 -subj "/CN=untrusted.test" -addext subjectAltName=DNS:untrusted.test -keyout other.key -out other.crt
# For the update server, which runs in a container of its own (run.sh --channel).
new_key -subj "/CN=updates.test" -keyout upd.key -out upd.csr
printf 'subjectAltName=DNS:updates.test,DNS:cdn.akeeba.com,DNS:akeeba-cdn.s3.amazonaws.com' > upd.ext
printf ',DNS:github.com,DNS:release-assets.githubusercontent.com\nbasicConstraints=CA:FALSE\n' >> upd.ext
openssl x509 -req -in upd.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 2 -extfile upd.ext -out upd.crt 2>/dev/null
cat upd.crt upd.key > updates.pem
chmod 600 updates.pem
cp ca.crt /usr/local/share/ca-certificates/pnptc-lab.crt
update-ca-certificates >/dev/null 2>&1

cat > /etc/apache2/sites-enabled/pnptc-tls.conf <<CONF
<VirtualHost *:443>
	ServerName sums.test
	ServerAlias getpanopticon.com
	DocumentRoot /var/www/html
	SSLEngine on
	SSLCertificateFile $d/sums.crt
	SSLCertificateKeyFile $d/sums.key
	CustomLog /tmp/pnptc-tls.log "%{SSL_TLS_SNI}x %U"
	Redirect 302 /pnptc-to-http http://sums.test/pnptc/good
	Redirect 302 /pnptc-to-https https://sums.test/pnptc/good
</VirtualHost>
<VirtualHost *:443>
	ServerName untrusted.test
	DocumentRoot /var/www/html
	SSLEngine on
	SSLCertificateFile $d/other.crt
	SSLCertificateKeyFile $d/other.key
	CustomLog /tmp/pnptc-tls.log "%{SSL_TLS_SNI}x %U"
</VirtualHost>
CONF
a2enmod -q ssl
apache2ctl graceful
for i in 1 2 3 4 5 6 7 8 9 10; do
	curl -s -o /dev/null https://sums.test/ && exit 0
	sleep 1
done
echo "HTTPS did not come up" >&2
exit 1
