---
title: "Ask the Reports (Retrieval Answers on Laravel Cloud)"
created: "26-12-05"
updated: "26-12-06"
status: superseded
branch: "Not created yet. Cut from staging as feat/ask-reports when approved."
base: staging
predecessor: null
---

# Ask the Reports (Retrieval Answers on Laravel Cloud)

## Objective

Draft only. The owner asked on "26-12-05" whether retrieval-augmented answers (RAG) can run on Laravel Cloud, and how the vector table gets populated. Nothing here is approved or built. The first slice lets a signed-in Capitol user ask a question about the COA reports and read an answer that quotes the report text and links the PDF page.

## How It Works

Three steps, and the middle one is the "populate the vector database" step.

1. **Index (offline, repeatable).** Read each stored COA PDF page by page with the existing `readPages` in `tools/coa/parsing/reader.py`. Cut each page into chunks and save the chunk text, municipality, report year and page number. Send the chunks to an embedding model and save each vector next to its chunk.
2. **Retrieve (per question).** Embed the question with the same model. `whereVectorSimilarTo` on the `vector` column returns the closest chunks.
3. **Answer (per question).** Send the question and only the retrieved chunks to Claude with the instruction to answer from them and to say so when they do not contain the answer. The page returns the answer with each chunk's municipality, year and PDF page link.

Population is a command, not a runtime step: `php artisan reports:index`. It skips chunks whose text hash is unchanged, so rerunning costs nothing, and it runs once per environment, like `finances:import`.

## Scope and Acceptance

Slice 0: prove it on Cloud (no code beyond one migration)
- [ ] On the staging cluster, `Schema::ensureVectorExtensionExists()` succeeds and a one-row `vector` insert and `whereVectorSimilarTo` query return it. Cloud's docs say pgvector is already installed on Serverless Postgres; this checks it on the cluster we use.
- [ ] Record the result in `deployment.md`, next to "Prove PostGIS First", which is still unproven too.

Slice 1: local database and CI carry pgvector (own `chore/` pull request, Docker rule)
- [x] The database image provides both PostGIS 3.5 and pgvector on Postgres 17, locally and in `ci.yml`. Cloud runs Postgres 17 (D50), so the version stays 17.
- [x] `composer doctor` reports the extension.

Slice 2: store and index
- [ ] A migration creates `report_chunks`: UUID public id, municipality code, report year, page, chunk text, text hash, `vector` column with the chosen dimension and an HNSW index. A factory and a model with the `AsVector` cast follow.
- [ ] `tools/coa/cli.py` gains one `pages` command that prints each PDF's page text as JSON, reusing `readPages`. No second PDF reader and no new PHP package.
- [ ] `reports:index` chunks pages, embeds new or changed chunks in batches, stores them, and prints counts. Rerun with no changes makes zero embedding calls.
- [ ] Chunk text, not vectors, is what the repository can keep (`data/`), so a laptop and Cloud index the same text. Vectors are rebuilt per environment.

Slice 3: ask
- [ ] A Query retrieves the closest chunks above a similarity threshold from `config/cagayan.php`. A Service sends them to Claude and returns a Data object: answer text plus the cited chunks.
- [ ] One Capitol route behind `auth` and `can:capitol`, a Form Request with a length limit from `config/cagayan.php`, and one Capitol page. Loading, empty (nothing relevant found), not available (index not built) and error states are handled.
- [ ] Rate limit per user and a daily cap on provider calls.
- [ ] Tests fake the provider with `Http::fake()`. They cover retrieval order, the threshold, the "not in the reports" answer, an unauthorized request, the rate limit and a provider failure.

## Deferred or Excluded

- Public access. A public box spends the team's money and needs abuse control; add it only after the Capitol version has been used.
- Streaming answers, chat history and follow-up questions.
- Any business record, sales figure, wish, workbook, or Staff-restricted data in the index. None of it is embedded or sent to a provider (privacy-rules.md).
- Answering from numbers the model computes. Figures in an answer are quoted from the page text; metrics stay SQL-defined (metrics.md).
- Reranking, hybrid full-text search and Scout.

## Open Decisions (owner)

1. **Unsigned figures.** Raw PDF text includes amounts that the ledger still holds as Pending or withholds. The app shows only signed-off or corroborated figures (D35, D45). Should an answer be allowed to quote an unsigned amount, with its page link, or must retrieval be limited to pages whose figures are signed off? This is a product rule, so it needs an answer before Slice 3.
2. **Embedding provider.** Anthropic has no embeddings endpoint. Options: Voyage, OpenAI, or another provider. This fixes the vector dimension, so it must be chosen before Slice 2. A key goes in Cloud's environment variables, never in the repository.
3. **How the model is called.** Option A, the `Http` client behind one Service for two endpoints (embeddings, messages): no new package. Option B, the first-party `laravel/ai` package: less code, but a new package needs approval and a line in `decisions.md`. Recommendation: A for the first slice. `whereVectorSimilarTo` takes a precomputed array, so retrieval needs no SDK either way.
4. **Corpus.** Start with the Executive Summary PDFs only. The start-a-business checklist could follow, but its content needs an official source and a verification date (AGENTS.md).
5. **Where indexing runs on Cloud.** The PDFs reach Cloud only through the bucket, and the private-disk change in "What Waits for Code Changes" in `deployment.md` has not landed. Until it does, index from a laptop against a cluster connection, or wait for that change.
6. **Region.** The Cloud docs page found during this check listed US East, while `deployment.md` says Singapore. Confirm Cloud offers Singapore for the cluster and the bucket before relying on either document.

## Decisions and Sources

- "26-12-05": pgvector is available on Laravel Cloud Serverless Postgres. Sources: [Cloud Serverless Postgres docs](https://laravel.com/cloud/docs/resources/databases/postgres), and the Laravel 13 Search docs (via Boost): "All Postgres databases on Laravel Cloud already have pgvector installed."
- "26-12-05": Laravel 13.34 has native vector support: `$table->vector('embedding', dimensions: N)->index()`, `Schema::ensureVectorExtensionExists()`, the `AsVector` cast and `whereVectorSimilarTo`. Source: Laravel 13 Migrations, Queries and Search docs.
- "26-12-05": the same pages do not name PostGIS for Cloud, so the staging PostGIS proof in `deployment.md` remains required.
- This plan becomes D52 in `decisions.md` once the owner approves it.

## Change History

| Date | Change | Reason / Reference |
| :- | :- | :- |
| "26-12-05" | Draft created | Owner asked whether retrieval answers work on Laravel Cloud and how the vector table is filled. |
| "26-12-06" | Superseded by [Ask Kita Question Box](../active/26-12-06-ask-kita.md). Slice 1 (pgvector in the database image) stays; nothing else was built. | Owner chose a public FAQ and figures box, with Upstash Vector holding a copy of repository JSON. |
| "26-12-06" | Slice 1 done ahead of approval: `docker/db/Dockerfile` adds pgvector 0.8.6 to `postgis/postgis:17-3.5` (from apt-archive.postgresql.org, since the image is Debian 11), CI installs it into the service container, the test database creates it, doctor checks it. Slice 0 commands added to `deployment.md`. | Owner asked to update the Postgres container for the RAG plan alongside the first Cloud deploy. Image build and a vector similarity query verified locally. |

## Verification and Handoff

Nothing built or run. The Cloud claims come from documentation only and are unverified on this project's cluster until Slice 0 runs.
