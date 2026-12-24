### Changed

- **Erasure.** `HttpBasicsEraser` commits every 250 records instead of locking all records of a subject in one transaction. A run that fails or times out keeps the finished batches, and the next call continues with the rest. It also reads the cache in groups instead of once per record. In a local PostgreSQL test with 100,000 records, the longest transaction took 0.2 seconds.

### Upgrade notes

- After a failed erasure, some records of the subject may already be erased. Call `erase()` again until it returns. The report and `SubjectErasedEvent` of the last run count only the records that were left.
