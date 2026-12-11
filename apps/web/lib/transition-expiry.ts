const maxTimeout = 2_147_483_647;

export function atTransitionExpiry(expiry: number, revalidate: () => void) {
  let timer: number;
  function schedule() {
    timer = window.setTimeout(() => {
      if (Date.now() < expiry) schedule();
      else revalidate();
    }, Math.max(0, Math.min(expiry - Date.now(), maxTimeout)));
  }
  schedule();
  return () => window.clearTimeout(timer);
}
