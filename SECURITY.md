# Security policy

## Reporting a vulnerability

Please report security problems privately, through GitHub:
**[Report a vulnerability](https://github.com/FluxImporter/wordpress/security/advisories/new)**
(the repository's **Security** tab, then **Report a vulnerability**).

Don't open a public issue or pull request for a vulnerability, and don't post it on the WordPress.org support forum.
Include:

- the versions of Flux Importer, WordPress and PHP, and whether the site is a multisite network;
- what an attacker can do, and what access they need (an anonymous visitor, a signed-in user with a given role, an
  Administrator, an application-password or agent client);
- the steps or a proof of concept that shows it.

We aim to acknowledge a report within a week, and to agree on a fix and a disclosure date with you. Fixes ship as a
new release on WordPress.org with a GitHub security advisory.

## Supported versions

Only the latest release gets security fixes.

## Scope

In scope: the plugin's code in this repository, its REST routes, its admin screens, its WP-CLI commands, its agent
abilities and its scheduled and triggered imports. Report problems in the Flux Importer Pro add-on for WordPress the
same way, and say in the report that it concerns Pro.

Out of scope: WordPress itself (report those to the [WordPress security team](https://wordpress.org/about/security/))
and other plugins.
