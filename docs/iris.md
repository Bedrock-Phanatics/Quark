# Iris backends

Iris is an optional Linux transport for managed Bifrost sessions. Install ext-iris for the PHP 8.4 ZTS
runtime used by Quark and enable `extension=iris.so`. Keep Quark's other required extensions, including
ext-bedwire for NBT. Bifrost continues to accept clients over NetherNet.

Create a dedicated persistent P-384 backend key under the Quark data directory. Give only the service
account access. Put the public output in the Bifrost backend's `identity_key`.

```sh
umask 077
openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:secp384r1 -out data/iris-identity.pem
openssl pkey -in data/iris-identity.pem -pubout -outform DER | openssl base64 -A
```

Edit the existing sections in `config/server.toml`. Use the public key of Bifrost's proxy signing key.
Every trusted proxy can assert player identities.

```toml
[network]
xbox-auth = true
proxy-only = true
trusted-proxy-keys = ["<base64 DER P-384 proxy signing key>"]

[transport]
name = "iris"

[transport.iris]
mode = "unix"
socket = "/run/quark/lobby.sock"
key-file = "data/iris-identity.pem"
```

Run both services under the same dedicated UID. Create the socket directory with mode 0700 and use
the same absolute socket path for Bifrost's `iris_path` with `transport = "iris_unix"`. The socket
uses OS peer credentials without encryption. Retain a unique backend address for transfer routing.

For a remote backend, set `network.bind-address` to a private numeric IP and `network.port` to the
TCP port reachable only from Bifrost. Set Bifrost's backend to `transport = "iris_tls"`, with its
own client credentials and a pin for Quark's server certificate. Replace the Iris section with:

```toml
[transport.iris]
mode = "tls"
key-file = "data/iris-identity.pem"
ca-file = "data/ca.pem"
cert-file = "data/server.pem"
tls-key-file = "data/server-key.pem"
proxy-spki = "<64 hex digits of the proxy client certificate SPKI SHA-256>"
```

Calculate each peer pin with `openssl x509 -in peer.pem -pubkey -noout | openssl pkey -pubin -outform DER | openssl dgst -sha256 -r`.
Use the first 64 hex characters. TLS requires both CA verification and the configured pin. Credentials
are read at startup. Drain sessions before rotation. To return to NetherNet, explicitly change both
backend transport settings and configure the corresponding NetherNet identity key.

## Session contract

Each player or transfer destination gets a new ordered Iris connection. Quark sends a fresh 32-byte
challenge Q. Bifrost returns a fresh 32-byte B, its 97-byte uncompressed P-384 point and a DER ECDSA
SHA-384 signature over `Bifrost-Iris-v1` followed by Q and B. Quark checks the key against the proxy
allowlist and signs `Quark-Iris-v1` followed by Q and B. For probes, Bifrost inserts a zero byte before
the point and signs with the domain `Bifrost-Probe-v1`. Quark returns a big-endian 32-bit online count
and signs `Quark-Probe-v1`, Q, B and that count, then closes without creating a player session.

Game messages each hold one Bedrock batch without the 0xfe prefix. NetworkSettings negotiates no
compression and subsequent batches start with 0xff. The signed proxy login must use the same verified
proxy key. Iris acknowledgements cover delivery to Bifrost on this connection only. Client latency
comes from Bedrock stack probes. A failed connection requires a new authenticated session. Never replay
unacknowledged batches. Iris closes TLS connections at the key usage limit and does not support KeyUpdate.
