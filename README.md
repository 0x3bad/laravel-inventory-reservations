![20 requests. 2 items left. Row locking in PostgreSQL.](images/cover.png)

<h1 align="center">Inventory under concurrency</h1>

<p align="center">
  <strong>How can 20 shoppers reserve two items and still leave one in stock?</strong><br>
  Reproduce a lost update and fix it with PostgreSQL row locks.
</p>

<p align="center">
  <a href="#run-the-experiment"><img alt="Run with Docker Compose" src="images/run.svg"></a><br>
  <a href="lab.php"><img alt="Read the Laravel implementation" src="images/source.svg"></a><br>
  <a href="#measured-results"><img alt="View PostgreSQL results" src="images/results.svg"></a>
</p>

<p align="center">
  <a href="https://github.com/zaidaltaleb3-tech/laravel-inventory-reservations/actions/workflows/check.yml"><img alt="PostgreSQL reservation tests" src="https://github.com/zaidaltaleb3-tech/laravel-inventory-reservations/actions/workflows/check.yml/badge.svg?branch=main"></a>
</p>

<p align="center">
  <strong>Engineering by Zaid Al Taleb</strong><br><br>
  <a href="https://github.com/zaidaltaleb3-tech"><img width="212" src="images/github.svg" alt="Follow Zaid on GitHub"></a><br>
  <a href="https://www.instagram.com/1337_3bad/"><img width="212" src="images/instagram.svg" alt="Instagram @1337_3bad"></a>
</p>

<p align="center">
  <a href="results.txt">Raw results</a> &nbsp; · &nbsp; <a href="#what-the-test-checks">Test design</a>
</p>

> [!TIP]
> Compare the number of reservations with the remaining stock. In the first unlocked run, all 20 shoppers got a reservation while the counter still showed one item left.

## Run the experiment

From the repository root with Docker Compose v2, run

```sh
docker compose up --build --exit-code-from lab
```

The command builds the PHP CLI, starts a disposable PostgreSQL instance and runs six cases. The database lives in memory and exposes no host port. Use `docker compose down` to remove the stopped containers and network.

![Illustration of the 20-attempt case with two reservations, 18 sold out and zero remaining](images/results.png)

## Measured results

One local run with PostgreSQL 17.12, PHP 8.4 and Illuminate Database 12.77. Each attempt requests one unit.

| Attempts | Initial units | Reserved without lock | Reserved with lock | Sold out with lock | Left with lock |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 20 | 2 | 20 | 2 | 18 | 0 |
| 100 | 10 | 100 | 10 | 90 | 0 |
| 1,000 | 50 | 382 | 50 | 950 | 0 |

[Captured CLI output with timings](results.txt)

Each batch uses **20 parallel PHP workers**, each with its own PostgreSQL connection. In the 1,000-attempt batch each worker executes 50 transactions in sequence. Times include process startup, connections, synchronization and worker shutdown. The unlocked control deliberately synchronizes its first reads, so these timings describe one reproduction of a race and cannot establish throughput.

## How twenty reservations consumed one unit

In the unlocked control, the workers pause after their first read until all twenty have seen the same quantity. Each computes the next value in PHP. PostgreSQL serializes the writes, but each writer assigns the same stale value, 1. A constraint that keeps inventory above or equal to zero passes even as twenty reservations commit.

![The second transaction waits for the first to reserve the last item and commit](images/race.png)

In the locked run, the workers start together. Inside each transaction, `lockForUpdate()` produces a `SELECT … FOR UPDATE`. Under PostgreSQL's default Read Committed isolation, a waiter reads the updated row after the previous writer commits. A worker that sees zero records a sold-out decision. Both the decision and any stock change commit together.

[Read the implementation](lab.php) · [PostgreSQL row locks](https://www.postgresql.org/docs/17/explicit-locking.html#LOCKING-ROWS)

## What the test checks

Every attempt has a unique ID. Each run uses an isolated schema. Missing attempts, worker failures and timeouts fail the command. The control must reproduce a lost update. The locked path checks both conditions below.

```text
reserved = min(initial stock, attempts)
reserved + remaining stock = initial stock
```

This experiment covers one product and one unit per unique attempt. A checkout with retried requests also needs idempotency. For multiple products, take locks in a consistent product order to reduce deadlock risk.
