/** Local copies only. The worker never serves these keys as URLs. */
const DOCUMENTS = 'trips-documents';

function prefix(user: string, trip: string): string {
  return `/documents/${encodeURIComponent(user)}/${encodeURIComponent(trip)}/`;
}

export async function documents(user: string, trip: string): Promise<string[]> {
  const cache = await caches.open(DOCUMENTS);

  return (await cache.keys()).map(({ url }) => new URL(url).pathname).filter((path) => path.startsWith(prefix(user, trip)));
}

export const documentName = (key: string) => decodeURIComponent(key.split('/').pop() ?? '');

export async function storeDocument(user: string, trip: string, file: File): Promise<string> {
  if (file.size > 20 * 1024 * 1024) throw new Error('Choose a file under 20 MB.');
  const bytes = new Uint8Array(await file.slice(0, 8).arrayBuffer());
  const starts = (...magic: number[]) => magic.every((value, index) => bytes[index] === value);
  const type = starts(37, 80, 68, 70, 45) ? 'application/pdf'
    : starts(137, 80, 78, 71, 13, 10, 26, 10) ? 'image/png'
      : starts(255, 216, 255) ? 'image/jpeg' : null;
  if (!type) throw new Error('Choose a PDF, PNG or JPEG.');
  const key = prefix(user, trip) + crypto.randomUUID() + '/' + encodeURIComponent(file.name);
  await (await caches.open(DOCUMENTS)).put(key, new Response(file, { headers: { 'Content-Type': type } }));

  return key;
}

export async function removeDocument(key: string) {
  await (await caches.open(DOCUMENTS)).delete(key);
}

export async function openDocument(key: string) {
  const answer = await (await caches.open(DOCUMENTS)).match(key);
  if (!answer) throw new Error('This file is no longer on the device.');
  const link = document.createElement('a');
  link.href = URL.createObjectURL(await answer.blob());
  link.target = '_blank';
  link.rel = 'noopener noreferrer';
  link.click();
  setTimeout(() => URL.revokeObjectURL(link.href), 60_000);
}

/** Another account, revoked membership or explicit sign-out. */
export async function pruneDocuments(user?: string, allowed?: Set<string>) {
  const cache = await caches.open(DOCUMENTS);
  for (const { url } of await cache.keys()) {
    const [, , owner, trip] = new URL(url).pathname.split('/');
    if (owner !== user || !trip || !allowed?.has(trip)) await cache.delete(url);
  }
}
