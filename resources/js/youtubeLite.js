/**
 * YouTube Lite Embed - Facade Pattern
 *
 * Enhances .youtube-lite elements with click-to-play functionality.
 * The actual YouTube iframe is only loaded when the user clicks the
 * play button, dramatically improving page load performance.
 *
 * Delegated from the document rather than bound per embed: back/forward after wire:navigate restores a raw HTML
 * snapshot that drops any listener bound to the embeds, and morphed or lazy-loaded embeds need no setup either.
 */
document.addEventListener('click', (event) => {
    const embed = event.target.closest('.youtube-lite:not(.youtube-lite--active)');
    if (!embed) return;

    // The label is a fallback link to the video; play inline instead of following it.
    event.preventDefault();

    const embedUrl = embed.dataset.embedUrl;

    if (!embedUrl) {
        console.warn('YouTube lite embed missing data-embed-url', embed);
        return;
    }

    const iframe = document.createElement('iframe');
    iframe.src = embedUrl;
    iframe.title = 'YouTube video player';
    iframe.allow =
        'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
    iframe.referrerPolicy = 'strict-origin-when-cross-origin';
    iframe.allowFullscreen = true;

    // Mark as activated (hides play button via CSS)
    embed.classList.add('youtube-lite--active');

    embed.innerHTML = '';
    embed.appendChild(iframe);
    embed.style.cursor = 'default';
});
