# Automated releases / 自动发布

## English

This directory is self-contained after creating a new Git repository. It does not depend on the old remote, branch name, tags, local PHP path, or development `data/` directory. Keep `.github/`, `composer.json`, `composer.lock`, `config/release.php`, and the application source in the new repository.

Push a version tag after committing the release source:

```sh
git tag -a v1.0.0 -m "RCMAKER AI Gateway v1.0.0"
git push origin v1.0.0
```

`release.yml` validates the tag and generates release notes. The CLI and desktop jobs for each target run in parallel on Windows Server 2025:

| Platform | Architecture | Archive |
| --- | --- | --- |
| Windows | x86_64 | ZIP |
| Linux | x86_64 | tar.gz |
| Linux | ARM64 / aarch64 | tar.gz |
| macOS | Intel / x86_64 | tar.gz |
| macOS | Apple Silicon / aarch64 | tar.gz |

Release binaries bundle **PHP 8.6**. The preparation job resolves the latest stable `runchance/rcmaker-php` allowed by the release tag's Composer constraints and shares the resulting lockfile with all ten builds. Each build installs those exact dependencies and restores the tag's lockfile before verifying the source checkout. The native `RC\Cli\BuildBinary` applies the committed component profile and PHP source encryption in a private staging directory. It writes the tag and build mode into that copy of `config/release.php`. Desktop builds select the existing `console` static app.

The build host needs PHP and Composer. The framework downloads the Micro runtime for each target and encrypts the source with its Windows tool. It verifies the executable format and CPU, PHAR signature, source protection, package hashes, and macOS app signature. Windows packages also report their version and extensions through `--version` and `--build-info` before gateway bootstrap. GTK and WebKitGTK are Linux desktop runtime requirements. The publisher verifies the assets after all ten builds pass and publishes the completed Release.

No personal access token, translation API key, or custom signing secret is required. The publishing job uses GitHub's built-in `GITHUB_TOKEN` with `contents: write`; preparation and build jobs have read access. There is no automatic cleanup job or Actions deletion permission. GitHub Actions must be enabled in the destination repository. The hosted runtime/protection tools are obtained through the framework's official artifact repository. These packages are not Apple-notarized or Authenticode-signed.

The schema-3 Release includes 17 assets. It retains the CLI archives and four Unix CLI executables and adds five desktop archives. The remaining assets are the English notes, `SHA256SUMS`, and `release-manifest.json`. Desktop filenames follow `rcmaker-codex-gateway-<tag>-<platform>-desktop-<arch>` with ZIP on Windows and tar.gz on Linux and macOS. The publisher validates the Windows executables inside their ZIPs and records the extracted-file hashes in `SHA256SUMS` for installer compatibility. Packages carry the application, licensing notices and `.env.example`. Keep external `data/` and `.env` when upgrading.

The [README](../README.md#desktop-packages) covers desktop launch commands, platform requirements, and the console port. The startup banner and `--version` show the exact release tag.

### Notes and reruns

- The first version gets initial-release notes. Later versions compare with the highest lower ancestral SemVer tag; unrelated development tags are ignored. Stable releases ignore prerelease baselines. `v1.1.0-beta.1` is automatically marked as a prerelease.
- Default notes display every English change directly, without truncating the commit range. English commit titles remain a fallback. Chinese titles require reviewed English details; empty category placeholders and invented translations are not published.
- Add one `Release-Note-EN:` line per public change. Use `Release-Note-ZH:` for the corresponding Chinese commit description. The release preflight and public Release page read English notes.

  ```text
  Release-Note-EN: Preserve tool receipts when a stream is interrupted.
  Release-Note-ZH: 在流中断时保留工具回执。
  ```

- To replace the generated prose for a particular version, commit `.github/release-notes/v1.0.0.en.md` **before** creating its tag. An empty override or Chinese text in this English file is rejected. Legacy `.zh-CN.md` overrides are ignored.
- To repair missing or incorrect notes on an immutable historical commit, add `.github/release-notes/commits/<full-sha>.en.json`, a nonempty JSON array of single-line English changes. The release reads it from the tagged tree; it overrides that commit's note fields without exposing its private body or rewriting history. A version override still takes precedence.
- Run `node .github/scripts/release-notes.cjs --check` after committing and before tagging. The lightweight `release-note-preflight.yml` also checks pushes and pull requests, including the most recent release range and a just-tagged HEAD. Missing notes are reported together. Fixes must be committed into the tree selected by the release tag: rerunning an old tag does not load newer branch files. Do not move an already published release tag to repair its notes.
- In Actions, open **Release encrypted CLI and desktop binaries → Run workflow** and enter a tag containing the new framework's release files. Leave **publish** disabled for a build rehearsal. Enable it to retry a failed publication. The publisher resumes incomplete drafts and verifies published releases against their original manifests, including schema-1 and schema-2 proofs.
- Upload transport failures and HTTP 5xx responses are reconciled against the draft before retrying, with at most four upload attempts. Complete files are reused only after size and SHA-256 verification; a confirmed empty `starter` left by HTTP 502 may be removed from that draft. Unknown in-progress uploads, duplicate files, permission/rate-limit errors and checksum mismatches stop publication with diagnostic details. Server cooldowns are honored; excessive cooldowns leave the draft for a later run.
- To apply a publishing-script fix to a tag with these build files, use **Run workflow** from the branch containing the fix. Build inputs come from the tag and the publisher comes from the workflow commit. Historical tags can be rerun from their original workflow runs.
- `release-checks.yml` runs isolated CI contract tests for changes to the automation or version entry points. Dependabot opens monthly PRs for pinned Action updates; it does not auto-merge them.

### Storage and retention

**Historical Releases, their download assets and Git tags are retained.** Release assets have no total release-size or bandwidth limit; each release allows up to 1,000 assets, each smaller than 2 GiB. They are download attachments, not binaries committed into Git or stored in Git LFS. See [About releases](https://docs.github.com/en/repositories/releasing-projects-on-github/about-releases).

This public repository uses standard GitHub-hosted runners, covered by GitHub's [free public Actions usage](https://docs.github.com/en/billing/concepts/product-billing/github-actions). No post-publication job deletes intermediate build artifacts. They follow the repository's configured Actions retention (90 days by default; public repositories support 1–90 days), so failed publications and build rehearsals remain available for normal retries. Changing Actions retention does not delete Release downloads. See [Actions retention settings](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/enabling-features-for-your-repository/managing-github-actions-settings-for-a-repository).

Larger hosted runners, private-repository storage and Git LFS have separate billing rules; this workflow does not use larger runners or LFS for its release files. Existing published assets are never deleted or rewritten on reruns. Only stale or unexpected assets in the current unpublished draft can be replaced. To rebuild after Actions artifacts have expired, rerun the entire workflow or start a new manual run.

The hosted jobs verify release artifacts and publication. Test the desktop window on the intended operating system before adopting a package for daily use.

References: [GitHub-hosted runners](https://docs.github.com/en/actions/reference/runners/github-hosted-runners), [Release API](https://docs.github.com/en/rest/releases/releases), [immutable releases](https://docs.github.com/en/code-security/concepts/supply-chain-security/immutable-releases).

## 中文

删除旧 `.git`、重新初始化后，这套自动化仍可直接使用。它不依赖旧远程地址、分支名、历史标签、本机 PHP 路径或开发数据。请保留 `.github/`、`composer.json`、`composer.lock`、`config/release.php` 和应用源码。

先提交待发布源码，再创建并推送版本标签：

```sh
git tag -a v1.0.0 -m "RCMAKER AI Gateway v1.0.0"
git push origin v1.0.0
```

工作流自动生成英文发布说明，并统一在 Windows Server 2025 上并行打包 Windows x64、Linux x64/ARM64、macOS Intel/Apple Silicon 的 CLI 和桌面版。发行包内置 **PHP 8.6**。准备任务按发布标签的 Composer 约束解析最新稳定版 `runchance/rcmaker-php`，十份构建安装同一份锁文件中的依赖，随后恢复标签中的锁文件以校验源码。原生 `RC\Cli\BuildBinary` 应用已提交的组件配置和 PHP 源码加密。构建 tag 和模式写入隔离副本。桌面版选择现有 `console` 静态应用。

构建端准备 PHP 和 Composer。框架下载各目标平台的 Micro，用 Windows 工具加密源码，并检查可执行格式、CPU、PHAR 签名、源码保护、SHA-256 和 macOS 应用签名。Windows 包另通过 `--version` 和 `--build-info` 在网关初始化前查询版本和扩展。GTK 和 WebKitGTK 由 Linux 桌面运行环境提供。十份构建全部通过后，发布器核对附件并公开发布。

无需额外配置个人 Token、翻译 API Key 或签名密钥；使用 GitHub 自带 Token，发布任务有 `contents: write`，准备和编译任务为只读。没有自动清理任务，也不申请 Actions 删除权限。新仓库需要开启 Actions。PHP 与保护工具由框架官方资源库提供；本方案未包含 Apple 公证或 Windows Authenticode 签名。

Release 使用 schema 3，共 17 个附件。保留五份 CLI 压缩包和四份 Unix CLI 可执行文件，新增五份桌面压缩包，其余为英文说明、`SHA256SUMS` 和总构建清单。桌面包文件名为 `rcmaker-codex-gateway-<tag>-<系统>-desktop-<架构>`，Windows 使用 ZIP，Linux 和 macOS 使用 tar.gz。发布器校验 Windows ZIP 内的 EXE，解压后的文件哈希仍记入 `SHA256SUMS`，供一键安装脚本校验。安装包包含程序、许可证和 `.env.example`。升级时保留外置 `data/` 与 `.env`。

桌面版启动方式、系统依赖和端口见[中文 README](../README.zh-CN.md#桌面版)。启动 Banner 和 `--version` 显示完整 tag。

首版自动生成首发说明，后续按上一合法祖先版本计算变更。预发布标签如 `v1.1.0-beta.1` 会自动标记。提交时用 `Release-Note-EN:` 逐行填写公开变更，可添加 `Release-Note-ZH:` 作为中文提交说明。发布预检和 Release 页面读取英文说明。英文标题可作为回退，中文标题需要英文说明。

已存在提交遗漏说明时，可补交 `.github/release-notes/commits/<完整SHA>.en.json`，内容为非空英文单行说明数组，覆盖该提交的说明字段，无需改写历史。整版 `.github/release-notes/<tag>.en.md` 仍具有最高优先级。两种文件只从发布 tag 对应的已提交树读取。

提交后、打 tag 前运行 `node .github/scripts/release-notes.cjs --check`；独立轻量预检也会在 push 和 PR 时运行，覆盖最近版本范围和刚打 tag 的 HEAD，一次列出所有缺项。修复必须包含在发布 tag 指向的提交中，重跑旧 tag 不会加载分支上的新文件；不要为补说明移动已经正式发布的 tag。

Actions 中可手动运行 **Release encrypted CLI and desktop binaries**。选择已包含新版发布文件的 tag，关闭 **publish** 可做完整构建演练，开启后可发布或重试。发布器可以续传草稿，已公开版本按其原始清单验证。依赖 Action 使用固定 SHA，Dependabot 每月提交更新 PR。

上传网络故障或 HTTP 5xx 后，发布器先核对草稿附件，最多尝试上传四次。已完成文件通过大小与 SHA-256 校验后直接复用；HTTP 502 留下且确认仍为空的 `starter` 可在当前草稿内清理。状态不明的进行中上传、重复附件、权限／限流错误和校验不一致会停止发布并保留诊断原因。遵守服务端等待时间；等待要求过长时保留草稿，稍后再运行。

已包含新版构建文件的 tag 可在 **Run workflow** 选择带修复的分支，使用更新后的发布器。构建源代码仍取自原 tag。历史 tag 可通过原工作流记录重跑。

历史 Release、下载附件和 Git tags 均保留，不再发布一个版本就删除旧版本。GitHub Release 没有总容量或下载带宽限制，每个 Release 最多 1,000 个附件，每个附件小于 2 GiB；这些附件不写入 Git 仓库，也不使用 Git LFS。

公开仓库使用标准 GitHub runner 属于免费 Actions 使用范围。本工作流不主动删除中间构建产物，改为遵循仓库配置的保留期（默认 90 天，公开仓库可设 1–90 天），便于失败重试。Actions 产物到期不影响 Release 下载。大规格 runner、私有仓库存储和 Git LFS 另有计费规则，本工作流没有使用大规格 runner 或 LFS 保存发布文件。重跑时兼容旧版含独立 EXE 的 schema-1 清单及历史中英说明，不修改已经公开的附件；仅替换当前未发布草稿中的错误或多余附件。产物到期后需要重新编译时，重跑全部任务或新建手动运行。

GitHub 托管任务负责校验发行包和发布流程。桌面窗口和应用功能在目标系统上验收。
