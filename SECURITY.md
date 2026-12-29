# Private reporting

Report vulnerabilities privately to the maintainers via GitHub private vulnerability reporting if enabled. Omit credentials, customer URLs and live exploits. Include versions, impact and a minimal isolated reproduction.

## Trust boundaries

An agent credential can falsify that agent's measurements. Revoke compromised agents, issue new invitations and use independent regions with majority evaluation. An administrator can direct traffic from every enrolled network. Limit operator access, apply outbound firewall rules, restrict the DNS resolver and keep internal CIDR exceptions small. Network translation and local routes can expose otherwise private destinations. Never put secrets in target URLs. No public sign-up is available.

Terminate HTTPS at a trusted proxy. Restrict console access and exclude Authorization headers and enrollment responses from request logs. Protect the database, buffer and backups. Never expose Redis or the database. Keep APP_KEY and delivery tokens in a secret store and rotate on disclosure. Configure only trusted webhook destinations. Webhook delivery may be repeated after a crash. Deduplicate using the alert ID.
