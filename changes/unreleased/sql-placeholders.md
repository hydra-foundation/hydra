---
section: Database
kind: added
---
`Placeholders` binds a list to `IN (…)`, which one `?` cannot. `Placeholders::list($values)` is `?, ?, ?` for three values, and `Placeholders::chunks($values)` is the distinct values in pieces of at most 500, under every driver's cap on a statement's parameters:

```php
foreach (Placeholders::chunks($ids) as $chunk) {
    $rows = $db->select('SELECT … WHERE id IN (' . Placeholders::list($chunk) . ')', $chunk);
}
```

The SQL still holds only `?`, so every value is bound. An empty list is refused with an exception that says to return early: `IN ()` is a syntax error, and `IN (NULL)` matches nothing in a way that turns `NOT IN` wrong.

Soprano built this list by hand in over twenty repositories; it is the first of the SQL helpers in the roadmap.
