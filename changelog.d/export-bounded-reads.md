### Fixed

- **Data export.** `HttpBasicsExporter` no longer reads the replay headers and bodies that it leaves out of the result, and it reads 500 records at a time. In a local test with 100,000 records of 2 KB, the peak memory fell from 680 MB to 250 MB. The rest is the returned array, which still grows with the number of records.
