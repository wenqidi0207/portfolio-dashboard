GitHub 同步包 - Finnhub 修改版
================================

包内文件 (按原路径覆盖到仓库):
1. index.html
   - 快照还新鲜时 (20 分钟内), 不再用浏览器抓的腾讯/Yahoo 价格覆盖 Finnhub 价格
2. update-market.js
   - 美股报价以 Finnhub 为主源, Nasdaq/Yahoo/腾讯做历史和备用
   - key 从环境变量 FINNHUB_API_KEY 读取 (GitHub) 或 ~/.finnhub-api-key 文件读取 (lxi.be)
3. .github/workflows/market-data.yml
   - 只加了一行: 把仓库 Secret FINNHUB_API_KEY 传给脚本
   - 定时仍是每 30 分钟 (GitHub 上够用; lxi.be 上是每 5 分钟)
4. .gitignore
   - 防止误把 .finnhub-api-key 提交进仓库

你需要做的:
1. 把包内文件按路径覆盖到本地仓库 (index.html 和 update-market.js 在根目录,
   market-data.yml 在 .github/workflows/ 里面)
2. 在 GitHub 仓库 Settings -> Secrets and variables -> Actions ->
   New repository secret, 名称填 FINNHUB_API_KEY, 值粘贴你的 Finnhub API key
3. 提交并推送
4. 到 Actions 页面手动运行一次 "Update market data", 然后看 data/market.json
   里 8 个美股代码的 source 是否变成 Finnhub

注意:
- 不要把 API key 写进任何文件提交到仓库, 只放在 Secret 里
- data/market.json 不用手动更新, Actions 会自动生成
- 没加 Secret 也不会报错, 脚本会自动回退到 Nasdaq 等备用源
