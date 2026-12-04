# 部署说明（Docker / 云平台 / 自建）

本仓库是「影视仓订阅管理台（空白版）」的源码版，去掉了 Windows 专用 PHP 运行时（`php/` 目录），改用 Docker 运行，可以直接挂到任何支持 PHP 的服务器或云平台。

## 一、网页入口

- 管理台：`/manager.php`（根路径 `/` 会自动跳转）
- 激活页：`/activate.php`
- 订阅地址：`/sub.php?card=卡号&line=线路ID`

首次打开管理台会让你创建站长账号（用户名 / 密码 / 站点名称），这是唯一的管理员，创建完就能进后台。

## 二、平台部署（Docker）

平台会读取仓库里的 `Dockerfile`，镜像内是 PHP 8.2 + Apache：

| 项 | 值 |
| --- | --- |
| 端口 | 读取环境变量 `PORT`（默认 8080） |
| 站点根目录 | `/var/www/html` |
| 数据目录 | `/var/www/html/data`（JSON 文件存储，无数据库） |
| 健康检查 | `/manager.php` |

Render 用户可以直接用仓库里的 `render.yaml` 一键创建（New → Blueprint → 选本仓库）。

## 三、自建服务器（推荐长期使用）

```bash
git clone <本仓库地址> ysc && cd ysc
docker build -t ysc-manager .
docker run -d --name ysc --restart unless-stopped \
  -p 8080:8080 \
  -v $(pwd)/data:/var/www/html/data \
  ysc-manager
```

访问 `http://服务器IP:8080/manager.php`。

`-v` 把 `data` 挂到宿主机，卡号、线路、EMBY 凭据就不会随容器重建丢失。**这一步很重要**：平台免费实例的磁盘通常是临时的，重新部署会清空。

## 四、放在已有网站的子目录（不用 Docker）

把本仓库除 `Dockerfile`、`docker-entrypoint.sh`、`render.yaml` 之外的文件丢进网站根目录的 `emby/` 目录，入口 `emby/manager.php`，PHP 8.1+ 并开启 `curl`、`json`、`session` 即可。nginx 需要按 `deploy/nginx-emby.conf.example` 屏蔽 `data` 目录。

## 五、上线前必做

1. 立刻创建管理员账号，别用弱口令（首次访问不创建，任何人都能抢先创建）。
2. 确认 `data` 目录不能被直接访问（Apache 用自带的 `data/.htaccess`，nginx 用示例配置里的 deny）。
3. 配 HTTPS：`data` 里存的是 EMBY 账号密码和卡号，明文走 HTTP 等于公开。
4. 备份就是打包整个 `data` 目录。
