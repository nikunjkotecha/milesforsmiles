# Miles for Smiles

This repository contains the Miles for Smiles production homepage, registration and donation applications, policy pages, and UAT site. The production source comes from the December 21 handoff.

For a local preview, run `python3 -m http.server 8000` from the repository root and open <http://localhost:8000/uat/>.

## Deploy to Hostinger

Hostinger deploys the `main` branch to the site web root. The registration and donation applications use the existing private runtime directory outside that web root. Keep credentials, payment records, uploaded files, and private operations tools outside the repository and web root.
