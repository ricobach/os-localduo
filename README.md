# os-localduo

**Community-maintained OPNsense authentication plugin:** verify an OPNsense local user password, then require approval through Duo Push MFA. The plugin integrates with **System → Access → Servers**, without a separate authentication management page.

The plugin's PHP/JavaScript implementation has no known CPU-architecture-specific dependency. The current **prebuilt package repository targets OPNsense 26.7 on amd64**, because that is the build environment configured in GitHub Actions. Other OPNsense architectures may be able to run a package built for their architecture, but those builds are not currently published or verified here. Keep console access and an existing administrator session when first deploying MFA.

## Features

- Local database password verification before Duo Push; authentication succeeds only when both factors succeed.
- The OPNsense login username must identify the **same Duo user**. LocalDuo passes the username unchanged to Duo and does not provide username mapping.
- Duo integration key (IKEY), secret key (SKEY), API hostname and Push presentation options configured in the native authentication server editor.
- **Test Duo connection** validates the entered API credentials without sending a Push.
- Duo Push details can include firewall and service labels, source IP, and a validated **Login URL** (scheme, hostname and optional port).
- Optional **Cloudflare Tunnel client IP** handling: trust `CF-Connecting-IP` only from explicitly configured proxy peers, otherwise use the direct connection IP.
- Fail-closed handling of Duo errors, denials and timeouts, with sanitized diagnostic logging.
- Optional login progress modal through a managed Duo theme without modifying OPNsense core files.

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
2. Ensure each OPNsense user has an account in Duo with the **same username** (same spelling). LocalDuo does not translate usernames.
3. Enter the Duo **IKEY**, **SKEY** and **API hostname**; optionally set Push title, firewall and service labels.
4. Select **Test Duo connection** to check API credentials without generating a Push.
5. Save the server and use **System → Access → Tester** to verify end-to-end authentication.
6. Configure the intended Web GUI authentication servers, ensuring that an unintended alternate authenticator does not bypass Duo.

The SKEY is masked in the editor but is still present in the authenticated HTML source and saved in OPNsense configuration/backups. Masking is not encryption.

## Client IP through Cloudflare Tunnel

In **System → Access → Servers**, enable **Trust Cloudflare Tunnel client IP** and configure **Trusted tunnel/proxy peer IPs or CIDRs** for the immediate proxy/connector that connects to the Web GUI. These fields are disabled/empty by default. Only valid `CF-Connecting-IP` addresses received from the explicitly trusted peer are sent to Duo; otherwise the direct peer IP is used. The proxy must overwrite untrusted client headers. See [trusted-proxy setup and caveats](security/localduo/README.md#client-ip-behind-cloudflare-tunnel).

## Theme-based login progress

Open the LocalDuo authentication server under **System → Access → Servers** and use **Create Duo Theme**, **Activate Duo Theme**, or **Restore Original Theme**. The plugin copies the selected OPNsense theme and loads the login progress overlay through its `build/js/theme.js` file. The original installed theme remains unchanged. When submitting the login form, visitors see **Signing in…** and a reminder to check Duo Mobile. Authentication behavior is unchanged.

Choose the installed **Source theme** from the dropdown before creating or activating its Duo-enabled copy. The editor displays the effective active Web GUI theme, whether its Duo copy is ready or needs repair, and operation success/error messages. Creating a copy never activates it; restoration switches the active Duo theme back to its own recorded source, regardless of the dropdown selection. Changes affect the global Web GUI theme.

Use **Remove Unused Duo Themes** to delete verified managed Duo-theme copies that are not active. The interface shows the candidate names and asks for confirmation before deletion. If the current Web GUI theme is not a Duo theme, all verified Duo copies are eligible. If a Duo theme is active, it is excluded even when other copies are deleted. Original OPNsense themes, unrecognized directories, and the active theme are never deleted. The operation cannot be undone.

Keep a second administrator session and console recovery access available while changing themes.

## Security and limitations

LocalDuo fails closed on Duo API errors and uses fixed diagnostic reason codes rather than logging credentials, raw API responses or request signatures. Push request details are assembled from constrained values; an unrecognized login hostname is omitted.

**Deployment guidance:** validate successful and denied Push flows, invalid local passwords, timeout handling, and recovery access on the target OPNsense release. This is a community-maintained plugin distributed through a third-party repository, not an officially maintained OPNsense package. The managed Duo theme should be retested after OPNsense theme or firmware updates.

For technical details and compatibility notes, see the [plugin README](security/localduo/README.md).
