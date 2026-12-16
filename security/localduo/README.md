# os-localduo — plugin documentation

Native OPNsense local-account authentication followed by Duo Auth API Push MFA. The current GitHub Actions package and signed repository are built for **OPNsense 26.7 / amd64**. The plugin is implemented in PHP and JavaScript and has no known dependency on the CPU architecture; other OPNsense architectures may be compatible after an appropriate build and validation. Other architectures and releases are not covered by the current published package.

## Authentication behavior

The plugin verifies the user's password against the existing OPNsense local database, including the base provider's normal account checks, before contacting Duo. It performs preauthentication and sends an ordinary Duo Push only when an eligible Push-capable device is available. A login succeeds only after Duo reports an explicit approval; other outcomes and API errors deny access.

**Verified Push / number matching is not supported.** Keep console access and a separate working administrator session while testing. Review the Web GUI authenticator selection: permitting a non-MFA fallback server could bypass this plugin.

## Configure in System → Access → Servers

Create or edit an authentication server of type **Local Database + Duo Push**, with:

- **Duo integration key (IKEY)**, **Duo secret key (SKEY)** and **Duo API hostname** — required, stored with this server.
- **Duo Push title** — optional; leaving it blank uses Duo's default wording.
- **Duo Push firewall label** — optional; leaving it blank uses the firewall FQDN.
- **Duo Push service label** — defaults to `Web GUI`; leave blank to omit the Service line.
- **Trust Cloudflare Tunnel client IP** — off by default; enable only when the immediate connecting proxy is explicitly trusted.
- **Trusted tunnel/proxy peer IPs or CIDRs** — a comma- or space-separated list of immediate TCP peer addresses (up to 32), not the public Cloudflare edge networks unless those are the actual immediate peers.

The SKEY input is populated from the stored configuration, then visually masked by browser-side JavaScript. **Masking is not secrecy:** the value remains inspectable in the authenticated page HTML and is stored in `config.xml` and backups. The generic OPNsense auth server editor exposes text, dropdown and checkbox plugin field types; the masking relies on the editor rendering the plugin-supplied inline script.

**Test Duo connection** calls `/auth/v2/check` using the entered credentials. It tests API connectivity without initiating a Push. Save the authentication server and use **System → Access → Tester** to verify actual password-plus-Push behavior.

## Duo Push details

The request can include Firewall, Service, Source IP and **Login URL**, alongside Duo's standard approval context. The login URL is derived from the current Web GUI request and includes only the configured scheme, host and optional port (for example, `https://fw01.example.com:8443`), not paths, query parameters or credentials.

DNS hostnames must match the configured firewall name/FQDN or an **Alternate Hostname** under **System → Settings → Administration**. Valid IPv4 and IPv6 addresses are accepted. If the host is unavailable or unrecognized, the URL is omitted. Forwarded proxy headers are not trusted, so reverse proxies may prevent the external URL from being shown correctly.

This is a custom Duo Push detail; it does not control Duo Mobile's own website/domain field.

## Client IP behind Cloudflare Tunnel

By default the client/source IP is the connection peer (`REMOTE_ADDR`). This may be the `cloudflared` connector, HAProxy, or another reverse proxy, rather than the browser's public IP.

To display the user's IP in Duo Mobile:

1. Identify the **immediate TCP peer** that connects to the OPNsense Web GUI, such as the dedicated connector's local address or HAProxy's backend address. Check the Web GUI access logs or network path; do not assume the peer IP.
2. Configure **Trusted tunnel/proxy peer IPs or CIDRs** with that exact peer IP (prefer `/32` for IPv4 or `/128` for IPv6). For example, `127.0.0.1/32` is acceptable **only if no untrusted local process or service can send requests with forged headers**.
3. Enable **Trust Cloudflare Tunnel client IP** and save the authentication server.
4. Verify that your proxy **replaces or sanitizes client-supplied `CF-Connecting-IP`**, and that direct/untrusted connections cannot impersonate a trusted peer.

The plugin uses `CF-Connecting-IP` only if the option is enabled, the connecting peer matches the configured list, and the header is a single valid IPv4/IPv6 address. Invalid/absent headers, untrusted peers, or invalid configuration fall back to `REMOTE_ADDR`. The resolved address is used consistently for Duo preauthentication `ipaddr`, Duo authentication `ipaddr`, and the Push **Source IP** detail. It does not use `X-Forwarded-For` or automatically trust loopback/private networks.

**Security trade-off:** `CF-Connecting-IP` is not cryptographically authenticated to the plugin. Trust in the value rests entirely on your proxy boundary and header sanitization; a forged header from an allowed peer could give Duo an incorrect source-IP context. If the tunnel reaches HAProxy first, configure the immediate **HAProxy → Web GUI peer** and ensure HAProxy reliably forwards only sanitized Cloudflare client metadata.

## Theme-based login progress

The authentication server editor provides **Create Duo Theme**, **Activate Duo Theme**, and **Restore Original Theme** controls. A copied theme loads `/ui/js/localduo-login.js` through `build/js/theme.js` and shows **Signing in…** while Duo authentication is pending. The original theme and OPNsense core login template are not modified. Select a source theme from the dropdown. The editor reports the active Web GUI theme, the selected Duo copy's readiness, and operation results. Creating and activating remain separate explicit actions.

From version **0.9_9**, the legacy core-file patcher and its Enable/Disable controls are removed. **Before upgrading from older versions**, run `configctl localduo disable` and verify `configctl localduo status` reports `disabled` if you had previously enabled the legacy patch. No automatic changes are made to core files during upgrade.

## Diagnostics, access and limitations

LocalDuo uses fixed diagnostic reason codes for local-password failures, Duo preauthentication denials, Push denials/timeouts and Duo network/API failures. Username and source-IP logging is sanitized. It does not log passwords, IKEY/SKEY, API bodies, signatures, or raw exception strings.

The connection-test API has its own plugin ACL. Theme management is restricted to full administrators and uses privileged `configd` operations.

This is a community-maintained authentication plugin. Test the GUI integration, TLS/DNS failures, Push approval/denial, retry behavior and recovery procedures on the target OPNsense installation. The optional GUI customization and authentication code have different operational risks, and both should be validated before production use.

For installation, signing-key fingerprint and package repository configuration, see the [repository README](../../README.md) and [publishing documentation](../../docs/PUBLISHING.md).


## Theme-based login progress and package upgrades

Theme-only login feedback is available in **0.9_9** and later. The older core-file patcher is no longer packaged. See the [upgrade instructions](../../README.md#upgrade-from-the-legacy-core-login-patch) before installing.
