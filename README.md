# Miles for Smiles

This repository contains the supplied Miles for Smiles snapshot, including the UAT page and its image assets. Hostinger serves the existing registration and donation backend, policy routes, and Cloudflare endpoints.

For a local preview, run `python3 -m http.server 8000` from the repository root and open <http://localhost:8000/uat/>.

## Deploy to Hostinger

In the GitHub repository's `hosting` environment, configure the variables `SSH_DEPLOY_HOST`, `SSH_DEPLOY_USER`, and `SSH_DEPLOY_PORT`. Add `SSH_DEPLOYMENT_KEY` for the authorized Hostinger key and `SSH_KNOWN_HOSTS` containing the verified Hostinger host key entry. For a nonstandard port, the known-hosts entry uses `[host]:port`.

Pushes to `main` trigger **Deploy Miles for Smiles**. A push that changes only UAT website files syncs the tracked contents of `uat/`. A push that changes production website files or shared assets syncs all tracked website files. A push with no website changes skips the sync. Running the workflow manually from `main` syncs all tracked website files.

The deployment recognizes `index.html`, `favicon.ico`, `assets/`, `donate/`, `form/`, and `uat/`. The supplied snapshot includes UAT and shared assets. The live production entry point and backend remain on Hostinger until their source is added to Git. The script preserves server-only files and verifies deployed files using checksums. Remove retired server files separately.

`pending-footer.patch` records the earlier desktop wordmark adjustment that is already in the HTML.
