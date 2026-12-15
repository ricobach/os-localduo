# os-localduo

**Community-maintained OPNsense authentication plugin:** verify an OPNsense local user password, then require approval through Duo Push MFA. The plugin integrates with **System → Access → Servers**, without a separate authentication management page.

The plugin's PHP/JavaScript implementation has no known CPU-architecture-specific dependency. The current **prebuilt package repository targets OPNsense 26.7 on amd64**, because that is the build environment configured in GitHub Actions. Other OPNsense architectures may be able to run a package built for their architecture, but those builds are not currently published or verified here. Keep console access and an existing administrator session when first deploying MFA.

## Features

- Local database password verification before Duo Push; authentication succeeds only when both factors succeed.
- Duo integration key (IKEY), secret key (SKEY), API hostname and Push presentation options configured in the native authentication server editor.
- **Test Duo connection** validates the entered API credentials without sending a Push.
- Duo Push details can include firewall and service labels, source IP, and a validated **Login URL** (scheme, hostname and optional port).
- Optional **Cloudflare Tunnel client IP** handling: trust `CF-Connecting-IP` only from explicitly configured proxy peers, otherwise use the direct connection IP.
- Fail-closed handling of Duo errors, denials and timeouts, with sanitized diagnostic logging.
- Optional login progress modal with two manually controlled delivery methods: **theme-based integration (no core patch)** or legacy **Enable / Disable** login-page patching.

Only ordinary Duo Push is supported; **Verified Push / number matching is not supported**.

## Installation

**Package availability:** the instructions below use the published OPNsense 26.7 / amd64 repository. The plugin source is not inherently restricted to amd64, but a matching package must be built and tested for each other target architecture and OPNsense release.

The [installation script](scripts/install.sh) embeds the repository signing public key and verifies its SHA-256 fingerprint. It creates the key file and `pkg` repository configuration, refreshes the repository catalogue and installs the plugin. No separate public key download is needed.

**Recommended: download and review before running as root on a test firewall:**

```sh
fetch -o /tmp/localduo-install.sh https://raw.githubusercontent.com/ricobach/os-localduo/main/scripts/install.sh
less /tmp/localduo-install.sh
sh /tmp/localduo-install.sh
```

An alternative after reviewing the script is:

```sh
curl -fsSL https://raw.githubusercontent.com/ricobach/os-localduo/main/scripts/install.sh | sh
```

To configure only the repository, without installing the plugin:

```sh
sh /tmp/localduo-install.sh --repo-only
```

The script refuses to overwrite a different existing key or repository configuration. The configured files are:

- `/usr/local/etc/pkg/localduo.pub`
- `/usr/local/etc/pkg/repos/localduo.conf`

**Signing public key SHA-256 (DER SubjectPublicKeyInfo):**
`9f162d139f7504c586cd868383d99658ec4e73207ec118dc8979bb1d90735ea7`

Verify this fingerprint against an independently trusted copy: a downloaded installer verifying its own embedded key does not independently establish trust. The [public key](keys/localduo-repo-public.pem) and [publishing instructions](docs/PUBLISHING.md) are available in this repository.

## Configuration

1. In **System → Access → Servers**, create a server of type **Local Database + Duo Push**.
2. Enter the Duo **IKEY**, **SKEY** and **API hostname**; optionally set Push title, firewall and service labels.
3. Select **Test Duo connection** to check API credentials without generating a Push.
4. Save the server and use **System → Access → Tester** to verify end-to-end authentication.
5. Configure the intended Web GUI authentication servers, ensuring that an unintended alternate authenticator does not bypass Duo.

The SKEY is masked in the editor but is still present in the authenticated HTML source and saved in OPNsense configuration/backups. Masking is not encryption.

## Client IP through Cloudflare Tunnel

In **System → Access → Servers**, enable **Trust Cloudflare Tunnel client IP** and configure **Trusted tunnel/proxy peer IPs or CIDRs** for the immediate proxy/connector that connects to the Web GUI. These fields are disabled/empty by default. Only valid `CF-Connecting-IP` addresses received from the explicitly trusted peer are sent to Duo; otherwise the direct peer IP is used. The proxy must overwrite untrusted client headers. See [trusted-proxy setup and caveats](security/localduo/README.md#client-ip-behind-cloudflare-tunnel).

## Optional login progress overlay

The server editor exposes **two separate manual methods**. Neither is required for Duo authentication:

1. **Theme-based login progress (preferred, no core patch):** Select **Create Duo Theme**, followed by **Activate Duo Theme**. The plugin makes a copy of the current OPNsense theme and loads the progress indicator through its `build/js/theme.js` file. OPNsense's active theme is stored in the top-level `theme` configuration key. **Restore Original Theme** returns to the previous theme. This does not modify `/usr/local/www/authgui.inc`. Keep a second administrator session and console recovery access during activation.
2. **Login progress feedback (legacy core patch):** **Enable** inserts a JavaScript reference into `/usr/local/www/authgui.inc`; **Disable** removes it. The original options remain available for compatibility. Avoid enabling both methods at the same time.

With either method, submitting the normal login form displays a centered, non-dismissible **Signing in…** modal prompting the user to check Duo Mobile if requested. This does not confirm password acceptance; authentication and failure handling are unchanged.

**Upgrade note:** The theme controls require the updated `os-localduo` package (revision `0.9_8` or later). After publishing, refresh the configured signed package repository and upgrade the installed package, for example:

```sh
pkg update -r localduo -f
pkg upgrade -r localduo os-localduo
pkg info os-localduo
```

Version `0.9_8` fixes theme activation and restoration failing with an undefined `shell_safe()` PHP function when saving OPNsense configuration. If only the old Enable/Disable controls are visible, verify the installed package revision and confirm the published repository contains the new package. GitHub source changes alone do not update a running firewall. Reload the server editor after upgrading. Version `0.9_7` and later also repair Duo themes previously created by `0.9_6`: press **Create Duo Theme** again or **Activate Duo Theme** to add the loader at the correct path, then verify the active theme under **System → Settings → General**. Test in a private browser window with a second administrator session kept open.

### Why the legacy option patches the login page

OPNsense 26.7 does not expose a supported plugin hook for the unauthenticated login form. To display feedback without replacing the form or redesigning authentication, LocalDuo conditionally adds one JavaScript include to **`/usr/local/www/authgui.inc`**.

This is a **compatibility trade-off**, not the preferred long-term integration:

- `authgui.inc` belongs to OPNsense core; firmware updates may overwrite the change or alter its structure.
- The patcher checks for the expected anchor, detects the installed state, avoids duplicate changes and supports removal. It declines unfamiliar template layouts rather than risk rewriting the form.
- A core upgrade may require enabling the overlay again. The feature is optional and is never required for Duo authentication.

The theme-based method avoids patching core, but still depends on OPNsense's theme-loading behavior. **A supported OPNsense login-progress extension point** would remain preferable for robust long-term integration and other MFA providers.

## Security and limitations

LocalDuo fails closed on Duo API errors and uses fixed diagnostic reason codes rather than logging credentials, raw API responses or request signatures. Push request details are assembled from constrained values; an unrecognized login hostname is omitted.

**Deployment guidance:** validate successful and denied Push flows, invalid local passwords, timeout handling, and recovery access on the target OPNsense release. This is a community-maintained plugin distributed through a third-party repository, not an officially maintained OPNsense package. The optional login-template patch may need re-enabling after OPNsense updates.

For technical details and compatibility notes, see the [plugin README](security/localduo/README.md).
