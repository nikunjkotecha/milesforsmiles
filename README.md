# Miles for Smiles

This repository contains the supplied Miles for Smiles snapshot, including the UAT page and its image assets. Hostinger serves the existing registration and donation backend, policy routes, and Cloudflare endpoints.

For a local preview, run `python3 -m http.server 8000` from the repository root and open <http://localhost:8000/uat/>.

## Deploy to Hostinger

Add `SSH_DEPLOYMENT_KEY` as a secret in the GitHub repository's `hosting` environment. Its public key must be authorized on Hostinger. The SSH endpoint is in `scripts/deploy_code.sh`, and the pinned public host key is in `scripts/hostinger_known_hosts`.

Pushes to `main` trigger **Deploy Miles for Smiles**. Changes to UAT files or deployment configuration sync only the tracked contents of `uat/` unless production website files or shared assets also change. Changes to production website files or shared assets sync all tracked website files. A push that changes neither website files nor deployment configuration skips the sync. Running the workflow manually from `main` syncs all tracked website files.

The deployment recognizes `index.html`, `favicon.ico`, `assets/`, `donate/`, `form/`, and `uat/`. The supplied snapshot includes UAT and shared assets. The live production entry point and backend remain on Hostinger until their source is added to Git. The script preserves server-only files and verifies deployed files using checksums. Remove retired server files separately.
