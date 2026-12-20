/** Matches App\Support\Format::bytes so sizes shown by the server and the folder tree look the same. */
export function formatBytes(bytes: number): string {
  const units = ['B', 'kB', 'MB', 'GB', 'TB', 'PB'];
  const factor = bytes > 0 ? Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1) : 0;
  const value = bytes / 1024 ** factor;
  const text = value > 0 ? value.toFixed(2).replace(/\.?0+$/, '') : '0';
  return `${text} ${units[factor]}`;
}
