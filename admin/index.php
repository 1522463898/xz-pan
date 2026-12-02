<?php
/**
 * 让「/admin」与「/admin/」都能打开后台。
 * 真正的实现是同级的 admin.php，这里只做转发。
 */
require __DIR__ . '/../admin.php';
