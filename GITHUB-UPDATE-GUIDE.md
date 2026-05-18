# Borbila SafeOrder GitHub Update Guide

This plugin can update from a public GitHub Release asset named `borbila-safeorder.zip`.
Client sites must install one updater-enabled version first. After that, future releases will appear in the WordPress plugin update screen.

## One-time setup

1. Create a GitHub account.
2. Create a new public repository named `borbila-safeorder`.
3. Keep these plugin constants matching your repository:

```php
define( 'BOS_GITHUB_OWNER', 'aynulislamboss-glitch' );
define( 'BOS_GITHUB_REPO', 'borbila-safeorder' );
define( 'BOS_GITHUB_ASSET', 'borbila-safeorder.zip' );
```

If your GitHub username changes, update `BOS_GITHUB_OWNER` in `borbila-safeorder.php`.

## First push

Run these commands from the plugin folder:

```bash
git init
git add .
git commit -m "Initial Borbila SafeOrder release"
git branch -M main
git remote add origin https://github.com/aynulislamboss-glitch/borbila-safeorder.git
git push -u origin main
```

## Create a release that clients can update to

1. Increase the plugin version in `borbila-safeorder.php` in both places:

```php
 * Version: 4.0.1
define( 'BOS_VERSION', '4.0.1' );
```

2. Commit and push:

```bash
git add .
git commit -m "Release 4.0.1"
git push
```

3. Create and push a matching tag:

```bash
git tag v4.0.1
git push origin v4.0.1
```

GitHub Actions will automatically create a Release and attach `borbila-safeorder.zip`.
WordPress client sites will then see the update from **Dashboard > Updates** or **Plugins**.

## Important

- The direct GitHub updater requires a public repository or public release asset.
- Do not use a private GitHub token inside the plugin. Any client can read plugin files.
- If you need private paid updates, use a Borbila update server instead of direct GitHub downloads.
- The release tag must be higher than the installed plugin version.
- The release ZIP must contain the top folder `borbila-safeorder/`.
