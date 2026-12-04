<h1 align="center">欢迎使用 Lolimeow🕊️纸鸢版 Wordpress主题</h1>

<div align="center">

✨由白木对Lolimeow Wordpress主题进行二创~

</div>

<h5>🎉 对后台UI界面进行美化</h5>

<h5>⚒️ 修复部分功能的BUG问题</h5>

<h5>🥰 新增若干功能</h5>

<div align="center">
<h3>😘投喂~支持一下💕</h3>
</div>
<div align="center">
<img src="https://gl.baimu.live/wp-content/uploads/skm.jpg" alt="投喂图" width="500" height="281" />
<a href="https://github.com/Misaka273/lolimeow-shiroki" target="_blank">本项目地址</a>
</div>

## 主题包覆盖安装

服务器部署本次安装修复、并加载此主题后，会根据包内 `style.css` 的主题名称或文本域识别本主题，将解压后的源目录统一为服务器上的原主题目录名，再覆盖安装。例如 `lolimeow-shiroki.zip`、带版本号的 `lolimeow-shiroki-16.35.zip` 或自定义名称的 ZIP，都会更新原来的 `wp-content/themes/lolimeow-shiroki/`，不会另建以版本号、包装目录或随机后缀命名的主题目录。主题目录在服务器上改过名时，同样沿用其实际目录名。

覆盖时更新主题代码，服务器原有的 `assets/images/` 整个目录保持原样；新包中的同名图片和新增图片均不替换该目录。原目录没有 `assets/images/` 时，使用包内自带图片。安装前会先完成图片保留准备，并通过 WordPress 临时备份保存旧主题；准备失败则停止替换，安装失败会恢复旧主题。根据包内主题信息识别的覆盖安装还会清理临时解压目录，并在请求结束时兜底恢复未完成的安装。

主题更新也会先归一化：更新包如果多套了一层目录、或解包后的根目录没有 `style.css`，会先在包内最多两层的子目录中定位真正的主题目录再安装；服务器上的主题目录已损坏或缺失 `style.css` 时同样能完成替换修复。

其他主题包仍使用 WordPress 默认安装流程；即使文件名与本主题相同，包内主题身份不匹配也会中止覆盖。此逻辑由主题代码加载，尚未部署修复、未加载此主题或首次安装的站点仍使用 WordPress 默认安装流程，因此正式发布的 ZIP 建议保留固定顶层目录 `lolimeow-shiroki/`。
