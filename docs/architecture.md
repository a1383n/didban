# Decision record

1. Laravel provides transactional SQL, scheduling, validation, queues and notification adapters in one process model. Workers and web processes share a schema.
2. Go packages concurrent execution and TLS in a small executable. Bounded batches trade throughput for predictable resource usage.
3. Inertia passes typed page data into Vue without adding a separate browser authentication API. A private Reverb event signals a refresh. The 15-second polling fallback increases read traffic when agents are idle.
4. Outbound pull works behind NAT. Idle clients still consume requests.
5. Versioned HTTP JSON is straightforward to inspect and test across languages. gRPC streaming could reduce overhead at larger scale.
6. Independent repositories let agents upgrade separately. The server owns the protocol and the adjacent-checkout demo catches drift.
7. SQLite simplifies single-machine setup. MariaDB supplies row locks for concurrent deployments. Redis queues can lose recent work during a crash, so SQL holds evaluation and alert state for retries.
8. A modular monolith keeps incident transitions and outbox writes in one transaction. Scheduling and delivery can scale as independent process roles.
9. Compose avoids cluster administration. A single database is a failure domain. Redundant database hosting and queue capacity planning remain operator responsibilities.

## Topology

```mermaid
flowchart LR
 Browser --> Vue --> Laravel
 Agent -->|HTTPS| Laravel
 Agent --> Target
 Laravel --> SQL
 Laravel --> Queue --> Worker --> SQL
 Worker --> Channels
```

```mermaid
flowchart TD
 Proxy --> Apache
 Apache --> MariaDB
 Apache --> Redis
 Scheduler --> MariaDB
 Scheduler --> Redis
 Redis --> Worker
 Worker --> MariaDB
```

```mermaid
erDiagram
 monitors ||--o{ rounds : schedules
 rounds ||--o{ probes : contains
 agents ||--o{ probes : executes
 monitors ||--o{ incidents : experiences
```

Users carry the admin flag. Alerts hold a channel identifier, message, attempt count, due time and receipt time independently of incident retention. Probe rows hold both assignment and optional single result, unique per agent per round.

## Protocol

```mermaid
sequenceDiagram
 Admin->>Server: Issue invitation
 Server-->>Admin: One-time credential
 Agent->>Server: Exchange credential
 Server-->>Agent: Permanent bearer
```

```mermaid
sequenceDiagram
 Scheduler->>SQL: Lock due monitor and create round
 Agent->>Server: Claim with limit
 Server->>SQL: Lock own pending jobs
 Server-->>Agent: Lease and timeout
```

```mermaid
sequenceDiagram
 Agent->>DNS: Resolve
 Agent->>Agent: Check every IP
 Agent->>Target: Dial selected IP
 Target-->>Agent: Response
 Agent->>Disk: Save result
```

```mermaid
sequenceDiagram
 Agent->>Server: Result UUID and lease
 Server->>SQL: Commit once
 Server->>Queue: Evaluate after commit
 Server-->>Agent: Receipt
 Agent->>Disk: Remove file
```

```mermaid
stateDiagram-v2
 [*] --> Open: consecutive failure threshold
 Open --> Acknowledged: admin
 Open --> Resolved: consecutive healthy threshold
 Acknowledged --> Resolved: consecutive healthy threshold
```

```mermaid
flowchart LR
 Transition --> Outbox --> Worker --> Channel
 Channel -->|success| Sent
 Channel -->|failure below limit| Outbox
```

```mermaid
stateDiagram-v2
 Online --> Offline: heartbeat older than 90 seconds
 Offline --> Online: heartbeat resumes
 Offline --> Revoked: administrator
 Online --> Revoked: administrator
```

A majority requires floor(N/2)+1 failures. Missing observations never count as failures. A partial response below threshold degrades the round. Only unanimous success advances recovery. An unresolved incident keeps the displayed service down until recovery. Maintenance blocks new claims and skips evaluations while active.

## Recovery boundaries

The unique round and agent pair is the work item. A transaction locks eligible rows on MariaDB. On SQLite, immediate transactions serialize competing writers with a five-second busy timeout. An abandoned lease can be claimed again before the round deadline. The authenticated agent, lease UUID and result UUID determine the receipt. A stale submission cannot advance an incident streak. The scheduler requeues open rounds at their deadline even if dispatch failed after a commit.

Incident writes and delivery intents share the evaluation transaction. Delivery jobs claim due intents atomically and leave them retryable if interrupted. An external receiver may process a message before the sender records success. Webhook consumers should deduplicate by alert ID. A lost WebSocket event delays the display until polling refreshes. Neither the database nor Redis is replicated by this configuration.

```mermaid
flowchart LR
  Proxy --> Apache
  Proxy --> Reverb
  Horizon --> Reverb
  Horizon --> MariaDB
  Horizon --> Redis
  Prometheus -->|Bearer| Apache
  Grafana --> Prometheus
```
