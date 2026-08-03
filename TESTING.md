# GalleryNFT WordPress Testing

Use a local or staging WordPress install first.

## Smoke Test

1. Copy `gallerynft-wordpress` into `wp-content/plugins/`.
2. Activate `GalleryNFT WordPress`.
3. Open `GalleryNFT` in wp-admin.
4. Enter a Sepolia or mainnet RPC URL.
5. Enter a known Gallery Collection Contract as the default contract.
6. Click `Validate default contract`.
7. Add a gallery reference:
   - contract: Gallery Collection Contract address
   - token ID: Gallery ID
8. Copy the generated shortcode into a page.
9. View the page and confirm:
   - gallery title/description render
   - cards render in a Bootstrap row
   - media does not break the layout
10. Connect a test wallet and confirm gallery creation and item add/edit/remove against Sepolia.
11. Confirm interactive HTML/SVG is sandboxed and video media uses a video element.

## Current Expected Limits

- Automatic Etherscan source verification is not implemented in the plugin. Contracts remain usable without verification.
- Bootstrap CSS is not enqueued by the plugin; your theme/LiveCanvas should provide it.
- Shortcode rendering is cached for 10 minutes using WordPress transients.
- Use Sepolia and a disposable test wallet while evaluating write operations.

## Things To Check

- PHP error log after shortcode render.
- Page load time for galleries with multiple NFTs.
- HTML/interactive NFTs inside iframes.
- Tezos items from GalleryNFT packed refs.
- How the output looks inside a LiveCanvas Bootstrap layout.
