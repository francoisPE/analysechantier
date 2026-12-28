CREATE TABLE IF NOT EXISTS llx_an_cache_dirty (
    projet_id INT NOT NULL PRIMARY KEY,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS llx_an_cache_facdet_task AS SELECT * FROM llx_an_facdet_task WHERE 1=0;
CREATE TABLE IF NOT EXISTS llx_an_cache_fafdet_task AS SELECT * FROM llx_an_fafdet_task WHERE 1=0;
