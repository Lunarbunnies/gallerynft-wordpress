# Contributing

Thanks for your interest in GalleryNFT WordPress.

## Development

1. Fork the repository and create a focused branch.
2. Install the plugin in a local or staging WordPress site running PHP 8.1 or newer.
3. Follow `TESTING.md` and test blockchain writes on Sepolia with a disposable wallet.
4. Run PHP syntax checks before opening a pull request:

```bash
find . -name '*.php' -print0 | xargs -0 -n1 php -l
```

5. Explain behavioral changes and any security implications in the pull request.

Never commit RPC keys, wallet private keys, `.env` files, database exports, uploaded media, or WordPress configuration files.

Bug reports and feature proposals are welcome as GitHub issues. Security vulnerabilities must follow `SECURITY.md`.
