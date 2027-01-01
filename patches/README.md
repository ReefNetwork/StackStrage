PHP 8.4 で `mysqli::ping()` が deprecated になったため、libasynql（`MysqliThread`）が
SQL クエリごとに

```
Deprecated: Method mysqli::ping() is deprecated since 8.4, because the reconnect feature has been removed in PHP 8.2 and this method is now redundant
```

をコンソールに出し続ける。`patches/libasynql-php84-mysqli-ping.patch` を libasynql の
ソース（`libasynql/src/`）に当ててから phar を焼くと消える。

```bash
cd libasynql
git apply ../patches/libasynql-php84-mysqli-ping.patch
```

- 置き換え後は `SELECT 1` で疎通確認する（mysqli は PHP 8.1 以降デフォルトで例外モードなので、
  切断済みなら `mysqli_sql_exception` を catch して従来どおり再接続ループに入る）。
- 上流 `poggit/libasynql` の `pm5` にも `ping()` が残っているため、上流が直すまでは手元で当てる。
