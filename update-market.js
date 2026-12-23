const fs = require('fs');
const http = require('http');
const https = require('https');
const path = require('path');

function firstExisting(candidates) {
  for (const candidate of candidates) {
    if (candidate && fs.existsSync(candidate)) return candidate;
  }
  return candidates[0];
}

// Deployment layout on lxi.be: this script lives in ~/portfolio-update/,
// the site in ~/public_html/, and the Finnhub key in ~/.finnhub-api-key
// (outside the web root, never in index.html or portfolio.json).
const portfolioFile = process.env.PORTFOLIO_FILE || firstExisting([
  path.join(__dirname, '..', 'public_html', 'portfolio.json'),
  path.join(__dirname, 'portfolio.json'),
  'portfolio.json'
]);
const marketFile = process.env.MARKET_FILE || (fs.existsSync(path.join(__dirname, '..', 'public_html'))
  ? path.join(__dirname, '..', 'public_html', 'data', 'market.json')
  : path.join(__dirname, 'data', 'market.json'));

function finnhubApiKey() {
  if (process.env.FINNHUB_API_KEY) return process.env.FINNHUB_API_KEY.trim();
  const candidates = [
    process.env.FINNHUB_KEY_FILE,
    path.join(__dirname, '..', '.finnhub-api-key'),
    path.join(__dirname, '.finnhub-api-key')
  ];
  for (const candidate of candidates) {
    if (candidate && fs.existsSync(candidate)) {
      const key = fs.readFileSync(candidate, 'utf8').trim();
      if (key) return key;
    }
  }
  return '';
}

function readPortfolio() {
  const raw = fs.readFileSync(portfolioFile, 'utf8').replace(/^\uFEFF/, '');
  let clean = '';
  let inString = false;
  let escaped = false;
  for (const char of raw) {
    if (escaped) {
      clean += char;
      escaped = false;
      continue;
    }
    if (char === '\\') {
      clean += char;
      escaped = true;
      continue;
    }
    if (char === '"') {
      clean += char;
      inString = !inString;
      continue;
    }
    clean += inString && char.charCodeAt(0) < 32 ? ' ' : char;
  }
  return JSON.parse(clean);
}

const portfolio = readPortfolio();
const items = [];
const itemCodes = new Set();
for (const item of (portfolio.holdings || []).concat(portfolio.watchlist || [])) {
  if (!itemCodes.has(item.code)) {
    itemCodes.add(item.code);
    items.push(item);
  }
}

function get(url, headers, redirectsLeft = 3) {
  return new Promise((resolve, reject) => {
    const request = (url.startsWith('https') ? https : http).get(url, { headers: headers || {} }, response => {
      if ([301, 302, 307, 308].includes(response.statusCode)) {
        response.resume();
        if (!response.headers.location || redirectsLeft <= 0) return reject(new Error(`redirect ${response.statusCode}`));
        return resolve(get(new URL(response.headers.location, url).href, headers, redirectsLeft - 1));
      }
      let body = '';
      response.setEncoding('utf8');
      response.on('data', chunk => { body += chunk; });
      response.on('end', () => {
        if (response.statusCode < 200 || response.statusCode >= 300) return reject(new Error(`HTTP ${response.statusCode}`));
        resolve(body);
      });
    });
    request.setTimeout(8000, () => request.destroy(new Error('timeout')));
    request.on('error', reject);
  });
}

function yahooSymbol(item) {
  if (item.market === 'HK') return `${item.code}.HK`;
  if (item.market === 'CN') return `${item.code}${item.code.startsWith('6') ? '.SS' : '.SZ'}`;
  return item.code;
}

function marketTimeZone(market) {
  if (market === 'HK') return 'Asia/Hong_Kong';
  if (market === 'CN') return 'Asia/Shanghai';
  return 'America/New_York';
}

function formatMarketDate(timestamp, timeZone) {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit'
  }).formatToParts(new Date(Number(timestamp) * 1000));
  const value = {};
  parts.forEach(part => { value[part.type] = part.value; });
  return `${value.year}-${value.month}-${value.day}`;
}

function yahooHistory(result, timeZone) {
  const timestamps = result.timestamp || [];
  const closes = result.indicators?.quote?.[0]?.close || [];
  const points = [];
  for (let index = 0; index < timestamps.length; index += 1) {
    const close = Number(closes[index]);
    if (!Number.isFinite(close)) continue;
    points.push({
      date: formatMarketDate(timestamps[index], timeZone),
      close
    });
  }
  return points.slice(-60);
}

function parseMarketNumber(value) {
  if (value == null) return NaN;
  const parsed = Number(String(value).replace(/[$,%+,]/g, '').trim());
  return Number.isFinite(parsed) ? parsed : NaN;
}

function nasdaqDate(value) {
  const parts = String(value || '').split('/');
  if (parts.length !== 3) return null;
  const month = parts[0].padStart(2, '0');
  const day = parts[1].padStart(2, '0');
  const year = parts[2].padStart(4, '0');
  return `${year}-${month}-${day}`;
}

function nasdaqHistory(payload) {
  const rows = payload?.data?.tradesTable?.rows || [];
  return rows.map(row => ({ date: nasdaqDate(row.date), close: parseMarketNumber(row.close) }))
    .filter(point => point.date && Number.isFinite(point.close))
    .sort((left, right) => left.date.localeCompare(right.date))
    .slice(-60);
}

async function nasdaqQuoteWithClass(symbol, assetClass) {
  const headers = {
    'User-Agent': 'Mozilla/5.0',
    Accept: 'application/json,text/plain,*/*',
    Origin: 'https://www.nasdaq.com',
    Referer: 'https://www.nasdaq.com/'
  };
  const encoded = encodeURIComponent(symbol);
  const info = JSON.parse(await get(`https://api.nasdaq.com/api/quote/${encoded}/info?assetclass=${assetClass}`, headers));
  const primary = info.data?.primaryData;
  if (!primary) throw new Error(`empty Nasdaq quote ${symbol}`);

  const price = parseMarketNumber(primary.lastSalePrice);
  if (!Number.isFinite(price)) throw new Error(`invalid Nasdaq quote ${symbol}`);
  const change = parseMarketNumber(primary.netChange);
  const changePct = parseMarketNumber(primary.percentageChange);
  let history = [];
  try {
    const fromDate = new Date(Date.now() - 100 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
    const toDate = new Date(Date.now() + 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
    const body = await get(`https://api.nasdaq.com/api/quote/${encoded}/historical?assetclass=${assetClass}&fromdate=${fromDate}&todate=${toDate}&limit=500`, headers);
    history = nasdaqHistory(JSON.parse(body));
  } catch (error) {
    console.warn(`${symbol}: Nasdaq history unavailable (${error.message})`);
  }
  let previous = Number.isFinite(change) ? price - change : NaN;
  if (!(Number.isFinite(previous) && previous > 0) && history.length >= 2) {
    previous = history[history.length - 2].close;
  }
  const changeAvailable = Number.isFinite(previous) && previous > 0;
  return {
    price,
    previousClose: changeAvailable ? previous : null,
    change: changeAvailable ? price - previous : null,
    changePct: changeAvailable ? (Number.isFinite(changePct) ? changePct : ((price - previous) / previous) * 100) : null,
    changeAvailable,
    source: 'Nasdaq',
    history
  };
}

async function nasdaqQuote(symbol) {
  let lastError;
  for (const assetClass of ['stocks', 'etf']) {
    try {
      return await nasdaqQuoteWithClass(symbol, assetClass);
    } catch (error) {
      lastError = error;
    }
  }
  throw lastError || new Error(`empty Nasdaq quote ${symbol}`);
}

async function yahooQuote(symbol, timeZone) {
  const headers = { 'User-Agent': 'Mozilla/5.0', Accept: 'application/json' };
  const encoded = encodeURIComponent(symbol);
  let body;
  for (const host of ['query1.finance.yahoo.com', 'query2.finance.yahoo.com']) {
    try {
      body = await get(`https://${host}/v8/finance/chart/${encoded}?interval=1d&range=3mo`, headers);
      break;
    } catch (error) {
      if (host === 'query2.finance.yahoo.com') throw error;
    }
  }
  const result = JSON.parse(body).chart?.result?.[0];
  if (!result?.meta?.regularMarketPrice) throw new Error(`empty quote ${symbol}`);
  const meta = result.meta;
  const price = Number(meta.regularMarketPrice);
  const closes = result.indicators?.quote?.[0]?.close || [];
  const validCloses = closes.filter(value => value != null).map(Number).filter(value => Number.isFinite(value));
  const history = yahooHistory(result, timeZone);
  // Yahoo's chartPreviousClose is the close before the requested range, not
  // necessarily the previous trading session. Prefer the quote's explicit
  // daily change, then an explicit previous close, then the prior daily bar.
  const explicitChange = Number(meta.regularMarketChange ?? meta.fulldayChange);
  let previous = Number(meta.regularMarketPreviousClose ?? meta.previousClose);
  if (!(Number.isFinite(previous) && previous > 0) && Number.isFinite(explicitChange)) {
    previous = price - explicitChange;
  }
  if (!(Number.isFinite(previous) && previous > 0)) {
    previous = validCloses.length >= 2 ? validCloses[validCloses.length - 2] : NaN;
  }
  if (!Number.isFinite(price)) throw new Error(`invalid quote ${symbol}`);
  const changeAvailable = Number.isFinite(previous) && previous !== 0;
  return {
    price,
    previousClose: changeAvailable ? previous : null,
    change: changeAvailable ? price - previous : null,
    changePct: changeAvailable ? ((price - previous) / previous) * 100 : null,
    changeAvailable,
    source: 'Yahoo Finance',
    history
  };
}

async function sinaQuotes(cnItems) {
  const codes = cnItems.map(item => `${item.code.startsWith('6') ? 'sh' : 'sz'}${item.code}`).join(',');
  const body = await get(`https://hq.sinajs.cn/list=${codes}`, { 'User-Agent': 'Mozilla/5.0' });
  const quotes = {};
  for (const line of body.split('\n')) {
    const match = line.match(/hq_str_(\w+)="([^"]*)"/);
    if (!match) continue;
    const fields = match[2].split(',');
    const price = Number(fields[3]);
    const previous = Number(fields[2]);
    if (!price || !previous) continue;
    quotes[match[1].replace(/^sh|^sz/, '')] = { price, previousClose: previous, change: price - previous, changePct: ((price - previous) / previous) * 100, changeAvailable: true, source: 'A-share quote' };
  }
  return quotes;
}

function tencentSymbol(item) {
  const code = String(item.code || '').trim().toUpperCase();
  if (item.market === 'HK') return `hk${code.replace(/\D/g, '').padStart(5, '0')}`;
  if (item.market === 'CN') return `${code.startsWith('6') ? 'sh' : 'sz'}${code}`;
  return `us${code}`;
}

async function tencentQuote(item) {
  const tSym = tencentSymbol(item);
  const headers = { 'User-Agent': 'Mozilla/5.0' };
  const body = await get(`https://qt.gtimg.cn/q=${encodeURIComponent(tSym)}`, headers);
  const match = body.match(/="([^"]+)"/);
  if (!match) throw new Error(`empty Tencent quote ${item.code}`);
  const f = match[1].split('~');
  const price = Number(f[3]);
  const previous = Number(f[4]);
  if (!Number.isFinite(price) || price <= 0) throw new Error(`invalid Tencent quote ${item.code}`);
  const changeAvailable = Number.isFinite(previous) && previous > 0;
  const change = Number.isFinite(Number(f[31])) ? Number(f[31]) : (changeAvailable ? price - previous : null);
  const changePct = Number.isFinite(Number(f[32])) ? Number(f[32]) : (changeAvailable && change != null ? (change / previous) * 100 : null);
  let history = [];
  if (item.market === 'US') {
    try {
      const kBody = await get(`https://web.ifzq.gtimg.cn/appstock/app/usfqkline/get?param=${encodeURIComponent(tSym)},day,,,60,qfq`, headers);
      const parsed = JSON.parse(kBody);
      const rows = parsed?.data?.[tSym]?.qfqday || parsed?.data?.[tSym]?.day || [];
      history = rows.map(r => ({ date: r[0], close: Number(r[2]) }))
        .filter(p => p.date && Number.isFinite(p.close))
        .slice(-60);
    } catch (error) {
      console.warn(`${item.code}: Tencent history unavailable (${error.message})`);
    }
  }
  return {
    price,
    previousClose: changeAvailable ? previous : null,
    change,
    changePct,
    changeAvailable,
    source: 'Tencent',
    history
  };
}

async function finnhubQuote(symbol, apiKey) {
  const body = await get(
    `https://finnhub.io/api/v1/quote?symbol=${encodeURIComponent(symbol)}`,
    { 'X-Finnhub-Token': apiKey }
  );
  const payload = JSON.parse(body);
  const price = Number(payload.c);
  const previous = Number(payload.pc);
  if (!(Number.isFinite(price) && price > 0)) throw new Error('no current price');
  const change = Number.isFinite(Number(payload.d)) ? Number(payload.d) : (previous > 0 ? price - previous : 0);
  const changePct = Number.isFinite(Number(payload.dp)) ? Number(payload.dp) : (previous > 0 ? (change / previous) * 100 : 0);
  return {
    price,
    previousClose: Number.isFinite(previous) && previous > 0 ? previous : null,
    change,
    changePct,
    changeAvailable: Number.isFinite(previous) && previous > 0,
    source: 'Finnhub',
    quoteTime: Number(payload.t) > 0 ? new Date(Number(payload.t) * 1000).toISOString() : null
  };
}


// --- Near-real-time mode -------------------------------------------------
// --auto (server cron, every minute): quotes-only Finnhub refresh most
// minutes, full update (history + FX + fallbacks) every 15 minutes.
// --quotes-only: force the fast path. No flag: full update (GitHub Actions).
function writeSnapshotAtomic(snapshot) {
  fs.mkdirSync(path.dirname(marketFile), { recursive: true });
  const tmpFile = `${marketFile}.tmp-${process.pid}`;
  fs.writeFileSync(tmpFile, `${JSON.stringify(snapshot, null, 2)}\n`);
  fs.renameSync(tmpFile, marketFile);
}

const lockFile = path.join(__dirname, '.update-market.lock');
function acquireLock() {
  try {
    const stat = fs.statSync(lockFile);
    if (Date.now() - stat.mtimeMs < 90 * 1000) return false;
  } catch (error) {}
  try { fs.writeFileSync(lockFile, String(process.pid)); } catch (error) {}
  return true;
}
function releaseLock() {
  try { fs.unlinkSync(lockFile); } catch (error) {}
}

async function quotesOnlyUpdate() {
  const apiKey = finnhubApiKey();
  if (!apiKey) throw new Error('FINNHUB_API_KEY not configured; refusing quotes-only update');
  let previousSnapshot = {};
  try { previousSnapshot = JSON.parse(fs.readFileSync(marketFile, 'utf8')); } catch (error) {}
  const usItems = items.filter(item => item.market === 'US');
  const results = await Promise.all(usItems.map(async item => {
    try { return [item.code, await finnhubQuote(item.code, apiKey)]; }
    catch (error) { console.warn(`${item.code}: Finnhub: ${error.message}`); return [item.code, null]; }
  }));
  const fresh = {};
  results.forEach(([code, quote]) => { if (quote) fresh[code] = quote; });
  if (!Object.keys(fresh).length) throw new Error('No Finnhub quotes returned; keeping previous snapshot');
  writeSnapshotAtomic({
    updatedAt: new Date().toISOString(),
    quotes: Object.assign({}, previousSnapshot.quotes || {}, fresh),
    history: previousSnapshot.history || {},
    fx: previousSnapshot.fx || {},
    fxHistory: previousSnapshot.fxHistory || {}
  });
  console.log(`Quotes-only update: ${Object.keys(fresh).length}/${usItems.length} Finnhub quotes`);
}

async function main() {
  const quotes = {};
  const cnItems = items.filter(item => item.market === 'CN');
  if (cnItems.length) {
    try { Object.assign(quotes, await sinaQuotes(cnItems)); } catch (error) { console.warn(`A-share source: ${error.message}`); }
  }
  const remainingResults = await Promise.all(items.filter(item => !quotes[item.code]).map(async item => {
    const errors = [];
    if (item.market === 'US') {
      try { return [item.code, await nasdaqQuote(item.code)]; }
      catch (error) { errors.push(`Nasdaq: ${error.message}`); }
    }
    try { return [item.code, await yahooQuote(yahooSymbol(item), marketTimeZone(item.market))]; }
    catch (error) { errors.push(`Yahoo: ${error.message}`); }
    try { return [item.code, await tencentQuote(item)]; }
    catch (error) {
      errors.push(`Tencent: ${error.message}`);
      console.warn(`${item.code}: ${errors.join('; ')}`);
      return [item.code, null];
    }
  }));
  remainingResults.forEach(([code, quote]) => { if (quote) quotes[code] = quote; });
  // Finnhub is the authoritative live quote for US symbols when a key is
  // configured; Nasdaq/Yahoo/Tencent above still supply history and act as
  // fallback if Finnhub fails for a symbol.
  const apiKey = finnhubApiKey();
  if (apiKey) {
    const usItems = items.filter(item => item.market === 'US');
    const finnhubResults = await Promise.all(usItems.map(async item => {
      try { return [item.code, await finnhubQuote(item.code, apiKey)]; }
      catch (error) { console.warn(`${item.code}: Finnhub: ${error.message}`); return [item.code, null]; }
    }));
    finnhubResults.forEach(([code, quote]) => {
      if (!quote) return;
      const history = quotes[code] && Array.isArray(quotes[code].history) ? quotes[code].history : [];
      quotes[code] = Object.assign({}, quote, { history });
    });
  } else {
    console.warn('FINNHUB_API_KEY not configured; using Nasdaq/Yahoo/Tencent quotes only');
  }
  const fx = {};
  const fxHistory = {};
  const fxPairs = portfolio.fx_pairs || [];
  const fxSymbols = Array.from(new Set(fxPairs.flatMap(p => [p.from, p.to]).filter(c => c && c !== 'USD')));
  if (fxSymbols.length) {
    try {
      const end = new Date().toISOString().slice(0, 10);
      const start = new Date(Date.now() - 35 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
      const body = await get(`https://api.frankfurter.dev/v1/${start}..${end}?base=USD&symbols=${encodeURIComponent(fxSymbols.join(','))}`);
      const payload = JSON.parse(body);
      const dates = Object.keys(payload.rates || {}).sort();
      for (const pair of fxPairs) {
        const key = `${pair.from}${pair.to}`;
        const points = [];
        for (const date of dates) {
          const row = payload.rates[date];
          if (!row) continue;
          const fromRate = pair.from === 'USD' ? 1 : Number(row[pair.from]);
          const toRate = pair.to === 'USD' ? 1 : Number(row[pair.to]);
          if (Number.isFinite(fromRate) && fromRate > 0 && Number.isFinite(toRate) && toRate > 0) {
            points.push({ date, value: toRate / fromRate });
          }
        }
        if (points.length) {
          fxHistory[key] = points;
          const latest = points[points.length - 1].value;
          const first = points[0].value;
          const changePct = first > 0 ? ((latest - first) / first) * 100 : 0;
          fx[key] = { rate: latest, changePct, source: 'ECB reference rates' };
        }
      }
    } catch (error) {
      console.warn(`FX history: ${error.message}`);
    }
  }
  if (!Object.keys(quotes).length && !Object.keys(fx).length) throw new Error('No market data returned');
  if (!Object.keys(quotes).length && items.length) throw new Error('No stock quotes returned; refusing to overwrite snapshot');
  let previousSnapshot = {};
  try { previousSnapshot = JSON.parse(fs.readFileSync(marketFile, 'utf8')); } catch (error) {}
  const previousQuotes = previousSnapshot.quotes || {};
  const previousHistory = previousSnapshot.history || {};
  const previousFx = previousSnapshot.fx || {};
  const previousFxHistory = previousSnapshot.fxHistory || {};
  const newHistory = {};
  const cleanQuotes = {};
  Object.entries(quotes).forEach(([code, quote]) => {
    if (Array.isArray(quote.history) && quote.history.length) newHistory[code] = quote.history;
    const cleanQuote = Object.assign({}, quote);
    delete cleanQuote.history;
    cleanQuotes[code] = cleanQuote;
  });
  const mergedQuotes = Object.assign({}, previousQuotes, cleanQuotes);
  const mergedHistory = Object.assign({}, previousHistory, newHistory);
  const mergedFx = Object.assign({}, previousFx, fx);
  const mergedFxHistory = Object.assign({}, previousFxHistory, fxHistory);
  writeSnapshotAtomic({ updatedAt: new Date().toISOString(), quotes: mergedQuotes, history: mergedHistory, fx: mergedFx, fxHistory: mergedFxHistory });
}

async function run() {
  const args = process.argv.slice(2);
  const quotesOnly = args.includes('--quotes-only')
    || (args.includes('--auto') && new Date().getUTCMinutes() % 15 !== 0);
  if (!acquireLock()) {
    console.log('Previous update still running; skipping this minute');
    return;
  }
  try {
    if (quotesOnly) await quotesOnlyUpdate();
    else await main();
  } finally {
    releaseLock();
  }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
