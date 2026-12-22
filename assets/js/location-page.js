/* Location pages: a refused offer photo gets one more try, then the category picture. */
(() => {
  const fallback = '../assets/images/category-apartments-638.webp';
  document.querySelectorAll('.category-card img').forEach(image => {
    let retried = false;
    const failed = () => {
      if (retried) { image.removeEventListener('error', failed); image.removeAttribute('srcset'); image.src = fallback; return; }
      retried = true;
      setTimeout(() => { if (image.srcset) image.srcset = image.srcset; else image.src = image.src; }, 4000);
    };
    image.addEventListener('error', failed);
    if (image.complete && image.currentSrc && !image.naturalWidth) failed(); // refused before this script ran
  });
})();
