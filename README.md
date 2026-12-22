# Miles for Smiles

This repository contains the supplied Miles for Smiles snapshot, including the UAT page and its image assets. Hostinger serves the existing registration and donation backend, policy routes, and Cloudflare endpoints.

For a local preview, run `python3 -m http.server 8000` from the repository root and open <http://localhost:8000/uat/>.

## Deploy UAT

In the GitHub repository's `uat` environment, configure the variables `SSH_DEPLOY_HOST`, `SSH_DEPLOY_USER`, and `SSH_DEPLOY_PORT`. Add `SSH_DEPLOYMENT_KEY` for the authorized Hostinger key and `SSH_KNOWN_HOSTS` containing the verified Hostinger host key entry. For a nonstandard port, the known-hosts entry uses `[host]:port`.

Run **Deploy UAT** from Actions on `main`. The script uploads and verifies only `domains/milesforsmiles.cnsptaamanora.org/public_html/uat/index.html`. The UAT images, shared assets, and server routes must already exist on Hostinger. `pending-footer.patch` records the earlier desktop wordmark adjustment that is already in the HTML.
