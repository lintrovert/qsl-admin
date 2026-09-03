# QSL 管理员控制系统

管理员可按托管台站登记收发卡、打印卡签和地址签，并记录直接邮寄的进度。

## 本机使用

准备 PHP 8.2 或更高版本，启用 PDO SQLite、mbstring、session、cURL、SimpleXML 和 OpenSSL。在项目根目录运行：

```sh
php -S 127.0.0.1:8093 -t public
```

在服务器本机打开 http://127.0.0.1:8093/ 创建首位管理员，再添加托管台站。Windows 也可以运行 `start-admin.cmd`。发布站点时，将文档根目录设置为 `public/`，使业务数据保存在网站根目录之外。
