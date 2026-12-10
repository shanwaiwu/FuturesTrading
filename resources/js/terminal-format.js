const number = new Intl.NumberFormat('zh-TW');
const taipeiDateTime = new Intl.DateTimeFormat('zh-TW', {
    timeZone: 'Asia/Taipei',
    hourCycle: 'h23',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
});

export const formatNumber = (value) => value == null ? '—' : number.format(value);
export const formatDateTime = (value) => value ? taipeiDateTime.format(new Date(value)) : '—';

export const sideNames = { buy: '買進', sell: '賣出' };
export const effectNames = { open: '新倉', close: '平倉' };
export const sessionNames = { day: '日盤', night: '夜盤' };
export const typeNames = { market: '市價 IOC', limit: '限價 ROD' };
export const orderStatuses = {
    processing: '處理中',
    accepted: '已受理',
    partially_filled: '部分成交',
    filled: '全部成交',
    cancelled: '已撤單',
    expired: '失效',
    rejected: '拒單',
};
