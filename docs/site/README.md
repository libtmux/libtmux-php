# Build the private PHP reference

The Composer package supplies the native declarations, PHPDoc, field catalogue, guide text and executable examples. The shared libtmux.org renderer turns those inputs into the versioned PHP documentation. The incremental Git bundle contains the private renderer changes and requires the shared docs commit `191af5e536204d15812287dd0889a730c9583f21`. [Workflow pins](workflows.json)

Run the API drift check with Composer.

```console
$ composer docs:api
```

After editing declarations or the example output manifest, refresh the generated reference and example guide.

```console
$ php scripts/site/export.php --write
```

Use a 64-bit Linux environment with Git, ripgrep, jq, PHP 8.5, Python 3, Node 26 and pnpm 12.15.0. Keep the PHP Git history so the exporter can identify the commit that last changed its source. The shared lockfile selects the site dependencies. The qualification script uses Corepack when available and checks published cross-port destinations over HTTPS.

Get the shared prerequisite in a separate checkout.

```console
$ git clone https://github.com/libtmux/docs.git ../shared-docs
```

From the PHP repository, choose a fresh output directory outside both checkouts.

```console
$ bash scripts/site/qualify.sh ../shared-docs ../php-site-output
```

The script builds from the PHP commit at `HEAD`. It verifies the bundle, checks out the exact shared builder and publisher definitions, and executes the builder's assembly step against the clean source clone. It checks the publisher's prefix rules and file inventory locally. Both publication inputs are disabled in the private workflow manifest.

Serve the assembled locale shells and PHP tree from the generated root.

```console
$ python3 -m http.server 8000 --directory ../php-site-output/assembled
```

Open `http://localhost:8000/en/php/latest/`. The same origin supplies the artifact's canonical URLs, fonts, Markdown twins, version manifest, declaration source pages and social images. `verification.json` records the library, exporter and shared Git identities. `links.json` lists local link counts, HTTP evidence for cross-port destinations and third-party links outside the package audit.

<!-- CI docs-only probe -->
