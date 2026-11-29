# DDNS on Route53
Router friendly client to update AWS Route53 entries for Dynamic DNS funtionality

<!-- buttons -->
[![Stars](https://img.shields.io/github/stars/ivancarlosti/domainsolutions?label=⭐%20Stars&color=gold&style=flat)](https://github.com/ivancarlosti/domainsolutions/stargazers)
[![Watchers](https://img.shields.io/github/watchers/ivancarlosti/domainsolutions?label=Watchers&style=flat&color=red)](https://github.com/sponsors/ivancarlosti)
[![Forks](https://img.shields.io/github/forks/ivancarlosti/domainsolutions?label=Forks&style=flat&color=ff69b4)](https://github.com/sponsors/ivancarlosti)
[![Downloads](https://img.shields.io/github/downloads/ivancarlosti/domainsolutions/total?label=Downloads&color=success)](https://github.com/ivancarlosti/domainsolutions/releases)
[![GitHub commit activity](https://img.shields.io/github/commit-activity/m/ivancarlosti/domainsolutions?label=Activity)](https://github.com/ivancarlosti/domainsolutions/pulse)
[![GitHub Issues](https://img.shields.io/github/issues/ivancarlosti/domainsolutions?label=Issues&color=orange)](https://github.com/ivancarlosti/domainsolutions/issues)  
[![License](https://img.shields.io/github/license/ivancarlosti/domainsolutions?label=License)](LICENSE)
[![GitHub last commit](https://img.shields.io/github/last-commit/ivancarlosti/domainsolutions?label=Last%20Commit)](https://github.com/ivancarlosti/domainsolutions/commits)
[![Security](https://img.shields.io/badge/Security-View%20Here-purple)](https://github.com/ivancarlosti/domainsolutions/security)
[![Code of Conduct](https://img.shields.io/badge/Code%20of%20Conduct-2.1-4baaaa)](https://github.com/ivancarlosti/domainsolutions?tab=coc-ov-file)
<!-- endbuttons -->

## Screenshots

Captured from a demo instance running PHP 8.5 with sample data.

| Login (Keycloak SSO) | Setup wizard |
| --- | --- |
| ![Login screen with the Login with SSO button](docs/screenshots/01-login.png) | ![Setup wizard to create the first admin user](docs/screenshots/02-setup-wizard.png) |

| Dashboard | Manage DDNS Entries |
| --- | --- |
| ![Dashboard with the DDNS update cURL command](docs/screenshots/03-dashboard.png) | ![Manage DDNS entries with add, update and delete actions](docs/screenshots/04-manage-ddns.png) |

| Manage AWS Credentials | Manage Users |
| --- | --- |
| ![Manage AWS credentials form](docs/screenshots/05-manage-aws.png) | ![Manage users list with SSO and password auth types](docs/screenshots/06-manage-users.png) |

| View All Logs |
| --- |
| ![All DDNS logs with pagination](docs/screenshots/07-view-logs.png) |

## Requirement:

* [Docker Compose](https://docs.docker.com/engine/install/)
* PHP 8.5 (bundled in the Docker image)
* Domain zone on AWS Route 53
* MySQL/MariaDB
* Keycloak for SSO

## Hosting instructions (Docker Compose with PHP + nginx + mysqli):

* Download `/docker` files on your server, example:
```
curl -o .env.example https://raw.githubusercontent.com/ivancarlosti/ddnsonroute53/main/docker/.env.example
curl -o docker-compose.yml https://raw.githubusercontent.com/ivancarlosti/ddnsonroute53/main/docker/docker-compose.yml
cp .env.example .env
```
* Edit both `.env`, `docker-compose.yml` files
  * `.env.example` is the fully commented template; your real values (and secrets) belong in `.env`, which is not tracked by git
  * This Docker Compose contains only PHP + nginx + mysqli as webserver, you can use a reverse proxy for SSL, default exposed port is `5666`, an external MySQL/MariaDB is required
* Start Docker Compose, example:
```
docker compose pull && docker compose up -d
```

## Service setup:

* Run `setup.php` on browser to set username and password
* Run `index.php` on browser to login
  * If Keycloak authenticates an account that is not authorized, use `Sign out of SSO and try another account` to end the Keycloak session and log in with a different user
* Access `Manage AWS Credentials` menu and fill required fields
* Access `Manage DDNS Entries` to add, edit and delete DDNS entries
* (optional) Access `Manage Users` to create new users, add/edit reCAPTCHA keys
* (optional) Set `RESTRICT_USERS` in `.env` to allow only specific e-mails and/or domains to use SSO — see [docs/configuration.md](docs/configuration.md)
* (optional) Access `View All Logs` to check last 30 days of entries created and/or updated

IAM required policy, remember to update `YOURZONEID` value to related domain zone ID and `subdomain.example.com.` to your domain or subdomain for service usage:

```
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": [
        "route53:ChangeResourceRecordSets",
        "route53:ListResourceRecordSets"
      ],
      "Resource": "arn:aws:route53:::hostedzone/YOURZONEID",
      "Condition": {
        "ForAllValues:StringLike": {
          "route53:ChangeResourceRecordSetsNormalizedRecordNames": [
            "*.subdomain.example.com."
          ]
        }
      }
    },
    {
      "Effect": "Allow",
      "Action": "route53:GetChange",
      "Resource": "*"
    }
  ]
}
```

## DDNS cURL update format:

To simplify the process, `[FQDN]` is also used as login for basic auth purposes.

Example: `https://[FQDN]:[PASSWORD]@subdomain.example.com/update.php?hostname=[FQDN]&myip=[IP]`

### Tested DDNS Custom URL:

TP-Link Omada Update URL:
* `https://[USERNAME]:[PASSWORD]@subdomain.example.com/update.php?hostname=[DOMAIN]&myip=[IP]`

Unifi Cloud Gateway custom server:
* `subdomain.example.com/update.php?hostname=%h&myip=%i`

<!-- footer -->
---

## 🧑‍💻 Consulting and technical support
* For personal support and queries, please submit a new issue to have it addressed.
* For commercial related questions, please [**contact me**][ivancarlos] for consulting costs.

[cc]: https://docs.github.com/en/communities/setting-up-your-project-for-healthy-contributions/adding-a-code-of-conduct-to-your-project
[contributing]: https://docs.github.com/en/articles/setting-guidelines-for-repository-contributors
[security]: https://docs.github.com/en/code-security/getting-started/adding-a-security-policy-to-your-repository
[support]: https://docs.github.com/en/articles/adding-support-resources-to-your-project
[it]: https://docs.github.com/en/communities/using-templates-to-encourage-useful-issues-and-pull-requests/configuring-issue-templates-for-your-repository#configuring-the-template-chooser
[prt]: https://docs.github.com/en/communities/using-templates-to-encourage-useful-issues-and-pull-requests/creating-a-pull-request-template-for-your-repository
[funding]: https://docs.github.com/en/articles/displaying-a-sponsor-button-in-your-repository
[ivancarlos]: https://ivancarlos.me
