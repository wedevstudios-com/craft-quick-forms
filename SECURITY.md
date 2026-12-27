# Security

## Reporting a problem

If you find a security problem in Quick Forms, please don't open a public issue. Report it privately, in one of
these ways:

- GitHub's private vulnerability reporting, under **Security → Report a vulnerability** in this repository;
- an email to support@wedevstudios.com with "Security" in the subject.

Please include:

- the version of Quick Forms and of Craft;
- what an attacker could do, and what they need for it (a visitor, a signed-in user with which permissions, an
  admin);
- the steps to reproduce it, or a proof of concept.

We confirm that we got your report, and keep you informed until it's fixed. Once a fix is released, we say so in
the [changelog](CHANGELOG.md) under "Security", and credit you if you like.

Please give us time to release a fix before you disclose the problem, and don't test on sites that aren't yours.

## Supported versions

Fixes go into the latest release. Update to it to get them.

## What's in scope

- what visitors can send to a form, and what a form shows;
- the control panel's screens and actions, and the permissions they check;
- the GraphQL and JSON endpoints, the console commands, the emails, webhooks and integration calls the plugin makes;
- how answers, files and keys are kept.

Problems in Craft itself, in another plugin, or in a service an integration calls belong to them. Settings that an
admin chose, such as `allowPrivateWebhooks`, work as documented.
