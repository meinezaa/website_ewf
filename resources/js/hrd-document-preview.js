import { renderAsync } from 'docx-preview';

window.renderHrdDocxPreview = async (url, stage) => {
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { Accept: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' },
    });
    if (!response.ok) throw new Error('DOCX preview request failed');

    stage.replaceChildren();
    await renderAsync(await response.arrayBuffer(), stage, stage, {
        className: 'hrd-docx',
        breakPages: true,
        ignoreWidth: false,
        ignoreHeight: false,
        ignoreFonts: false,
        ignoreLastRenderedPageBreak: false,
        renderHeaders: true,
        renderFooters: true,
        renderFootnotes: true,
        renderEndnotes: true,
        renderComments: false,
        renderAltChunks: false,
        useBase64URL: true,
    });

    stage.querySelectorAll('a[href]').forEach(link => link.removeAttribute('href'));
};
