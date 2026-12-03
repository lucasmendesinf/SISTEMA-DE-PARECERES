(() => {
  const looksHtml = value => /<(p|div|br|img|table)\b/i.test(String(value || ''));
  const escapeHtml = value => String(value || '').replace(/[&<>"']/g, char => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]));
  const imageSource = /^data:image\/(?:jpeg|jpg|png|webp|gif);base64,/i;
  const blockTags = new Set(['P', 'DIV', 'LI', 'H1', 'H2', 'H3', 'BLOCKQUOTE']);

  // Texto de uma celula: mantem as quebras de linha.
  function cellText(cell) {
    let text = '';
    const walk = node => node.childNodes.forEach(child => {
      if (child.nodeType === Node.TEXT_NODE) text += child.nodeValue.replace(/\s+/g, ' ');
      else if (child.nodeType === Node.ELEMENT_NODE && !['STYLE', 'SCRIPT'].includes(child.tagName)) {
        const breaks = child.tagName === 'BR' || blockTags.has(child.tagName);
        if (breaks) text += '\n';
        walk(child);
        if (blockTags.has(child.tagName)) text += '\n';
      }
    });
    walk(cell);
    return text.split('\n').map(line => line.replace(/\s+/g, ' ').trim()).filter(Boolean).join('\n');
  }

  // Linhas e colunas de uma tabela; tabela totalmente vazia e ignorada.
  function tableRows(table) {
    const rows = [...table.querySelectorAll('tr')].filter(row => row.closest('table') === table).map(row => [...row.children]
      .filter(cell => cell.tagName === 'TD' || cell.tagName === 'TH')
      .flatMap(cell => [cellText(cell), ...Array(Math.max(0, (Number(cell.getAttribute('colspan')) || 1) - 1)).fill('')]));
    const columns = Math.max(0, ...rows.map(row => row.length));
    if (!columns || !rows.some(row => row.some(Boolean))) return [];
    return rows.map(row => [...row, ...Array(columns - row.length).fill('')]);
  }

  const cellHtml = text => escapeHtml(text).replace(/\n/g, '<br>');
  const tableHtml = (rows, attributes = '') => `<table${attributes}><tbody>${rows.map(row => `<tr>${row.map(cell => `<td>${cellHtml(cell) || '<br>'}</td>`).join('')}</tr>`).join('')}</tbody></table>`;

  // Le um elemento (ou documento HTML) e devolve blocos de texto, tabela e imagem em ordem.
  function collectBlocks(root) {
    const blocks = [];
    let buffer = '';
    const flush = () => {
      const text = buffer.replace(/\s+/g, ' ').trim();
      if (text) blocks.push({type: 'text', text});
      buffer = '';
    };
    const walk = node => {
      node.childNodes.forEach(child => {
        if (child.nodeType === Node.TEXT_NODE) buffer += child.nodeValue;
        else if (child.nodeType === Node.ELEMENT_NODE) {
          const tag = child.tagName;
          if (tag === 'STYLE' || tag === 'SCRIPT') return;
          if (tag === 'TABLE') {
            flush();
            const rows = tableRows(child);
            if (rows.length) blocks.push({type: 'table', rows});
          } else if (tag === 'IMG') {
            flush();
            const src = child.getAttribute('src') || '';
            if (imageSource.test(src)) blocks.push({type: 'image', src});
          } else if (tag === 'BR') flush();
          else if (blockTags.has(tag)) { flush(); walk(child); flush(); }
          else walk(child);
        }
      });
    };
    walk(root);
    flush();
    return blocks;
  }

  function blocksFromValue(value) {
    const text = String(value || '').trim();
    if (!text) return [];
    if (!looksHtml(text)) {
      return text.split(/\r?\n\s*\r?\n/).map(part => part.replace(/\s+/g, ' ').trim()).filter(Boolean).map(part => ({type: 'text', text: part}));
    }
    return collectBlocks(new DOMParser().parseFromString(`<body>${text}</body>`, 'text/html').body);
  }

  // Valor gravado: texto simples quando nao ha imagens (compativel com o formato antigo)
  // ou HTML simples (<p> e <img>) quando ha imagens.
  function serializeBlocks(blocks) {
    if (blocks.every(block => block.type === 'text')) return blocks.map(block => block.text).join('\n\n');
    return blocks.map(block => {
      if (block.type === 'table') return tableHtml(block.rows);
      return block.type === 'image' ? `<p><img src="${block.src}"></p>` : `<p>${escapeHtml(block.text)}</p>`;
    }).join('');
  }

  // Cabecalho do documento (e a identificacao: dados do aluno, foto e titulo): valor
  // proprio do documento (true/false) ou, se nao definido: portfolio vem desmarcado e
  // parecer segue a configuracao geral ("Exibir cabecalho nos documentos").
  window.effectiveShowHeader = function effectiveShowHeader(value, documentType) {
    if (value === true || value === false) return value;
    if (documentType === 'portfolio') return false;
    try { return (JSON.parse(localStorage.getItem(HEADER_KEY) || '{}') || {}).showHeader !== false; } catch (_) { return true; }
  };

  window.wizardHeaderFieldHtml = function wizardHeaderFieldHtml() {
    return `<div class="field"><label class="final-text-option"><input type="checkbox" id="wizardShowHeader" ${effectiveShowHeader(wizard.showHeader, wizard.documentType) ? 'checked' : ''} onchange="toggleWizardHeader(this)"> Exibir cabeçalho e dados do aluno neste documento</label><small class="muted">Desmarcado, não aparecem o cabeçalho, os dados e a foto do aluno nem o título do documento.</small></div>`;
  };

  // Usado pela previa: cabecalho/identificacao do documento aberto no assistente.
  window.identificationVisible = function identificationVisible() {
    const current = typeof wizard !== 'undefined' && wizard ? wizard : {};
    return effectiveShowHeader(current.showHeader, current.documentType);
  };

  window.syncWizardHeaderUi = function syncWizardHeaderUi() {
    const checkbox = document.getElementById('wizardShowHeader');
    if (checkbox) checkbox.checked = identificationVisible();
  };

  window.toggleWizardHeader = function toggleWizardHeader(input) {
    wizard.showHeader = !!input.checked;
    if (typeof persistWizard === 'function') persistWizard();
    if (document.querySelector('#modal .review-box')) wizardReviewV2();
  };

  window.headerImageFor = function headerImageFor(header) {
    if (!header || header.headerMode === 'text') return '';
    return header.headerImage || '';
  };

  window.finalTextHasContent = value => blocksFromValue(value).length > 0;

  window.finalTextToHtml = function finalTextToHtml(value) {
    return blocksFromValue(value).map(block => {
      if (block.type === 'table') return tableHtml(block.rows, ' class="final-text-table"');
      return block.type === 'image'
        ? `<p class="final-text-image"><img src="${block.src}" alt="Imagem do texto final"></p>`
        : `<p>${escapeHtml(block.text)}</p>`;
    }).join('');
  };

  function blocksToEditorHtml(blocks) {
    // Depois de uma tabela no fim fica uma linha vazia para continuar escrevendo.
    return blocks.map((block, index) => {
      if (block.type === 'table') return tableHtml(block.rows) + (index === blocks.length - 1 ? '<div><br></div>' : '');
      return block.type === 'image' ? `<div><img src="${block.src}"></div>` : `<div>${escapeHtml(block.text)}</div>`;
    }).join('');
  }

  const editorHtml = value => blocksToEditorHtml(blocksFromValue(value));

  window.richFieldHtml = function richFieldHtml(id, value, placeholder, extraAttributes = '') {
    const button = (action, label) => `<button class="secondary" type="button" data-table-action="${action}" data-table-field="${id}">${label}</button>`;
    const toolbar = `<div class="rich-toolbar">${button('insert', 'Inserir tabela')}${button('add-row', '+ Linha')}${button('add-column', '+ Coluna')}${button('remove-row', 'Excluir linha')}${button('remove-column', 'Excluir coluna')}</div>`;
    return `<div class="rich-field-wrap">${toolbar}<div id="${id}" class="rich-field" contenteditable="true" role="textbox" aria-multiline="true" data-placeholder="${escapeHtml(placeholder || '')}" ${extraAttributes}>${editorHtml(value)}</div></div>`;
  };

  window.getRichFieldValue = function getRichFieldValue(id) {
    const field = document.getElementById(id);
    return field ? serializeBlocks(collectBlocks(field)) : '';
  };

  window.setRichFieldValue = function setRichFieldValue(id, value) {
    const field = document.getElementById(id);
    if (field) field.innerHTML = editorHtml(value);
  };

  // Ao colar entra apenas texto simples; tabelas (Word, Excel, paginas) continuam tabelas.
  document.addEventListener('paste', event => {
    const field = event.target.closest?.('.rich-field') || event.target.parentElement?.closest('.rich-field');
    if (!field) return;
    event.preventDefault();
    const html = event.clipboardData?.getData('text/html') || '';
    const insideTable = !!currentCell(field);
    if (!insideTable && /<table\b/i.test(html)) {
      const blocks = collectBlocks(new DOMParser().parseFromString(html, 'text/html').body).filter(block => block.type !== 'image');
      if (blocks.length) { document.execCommand('insertHTML', false, blocksToEditorHtml(blocks)); return; }
    }
    document.execCommand('insertText', false, event.clipboardData?.getData('text/plain') || '');
  });

  // Celula onde esta o cursor dentro do campo.
  function currentCell(field) {
    const node = window.getSelection()?.anchorNode;
    const element = node?.nodeType === Node.ELEMENT_NODE ? node : node?.parentElement;
    const cell = element?.closest('td,th');
    return cell && field.contains(cell) ? cell : null;
  }

  function placeCursor(element) {
    const range = document.createRange();
    range.selectNodeContents(element);
    range.collapse(true);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
  }

  const newCell = () => { const cell = document.createElement('td'); cell.innerHTML = '<br>'; return cell; };

  function insertTable(field) {
    const holder = document.createElement('div');
    holder.innerHTML = tableHtml([['', ''], ['', '']]) + '<div><br></div>';
    const nodes = [...holder.childNodes];
    // Entra depois do bloco onde esta o cursor; sem cursor no campo, no final.
    let anchor = window.getSelection()?.anchorNode;
    while (anchor && anchor.parentNode !== field) anchor = anchor.parentNode;
    const next = anchor ? anchor.nextSibling : null;
    nodes.forEach(node => field.insertBefore(node, next));
    field.focus();
    placeCursor(nodes[0].querySelector('td'));
  }

  // Botoes de tabela. O mousedown e cancelado para nao perder a posicao do cursor.
  document.addEventListener('mousedown', event => { if (event.target.closest?.('[data-table-action]')) event.preventDefault(); });
  document.addEventListener('click', event => {
    const button = event.target.closest?.('[data-table-action]');
    if (!button) return;
    const field = document.getElementById(button.dataset.tableField);
    if (!field) return;
    const action = button.dataset.tableAction;
    const cell = currentCell(field);
    if (action === 'insert') {
      if (cell) return alert('Coloque o cursor fora da tabela para inserir outra.');
      insertTable(field);
    } else {
      if (!cell) return alert('Clique dentro de uma célula da tabela primeiro.');
      const row = cell.parentElement;
      const table = cell.closest('table');
      const column = [...row.children].indexOf(cell);
      const rows = [...table.querySelectorAll('tr')];
      if (action === 'add-row') {
        const added = document.createElement('tr');
        [...row.children].forEach(() => added.append(newCell()));
        row.after(added);
        placeCursor(added.children[column]);
      } else if (action === 'add-column') {
        rows.forEach(item => { const added = newCell(); if (item.children[column]) item.children[column].after(added); else item.append(added); });
        placeCursor(row.children[column + 1]);
      } else if (action === 'remove-row') {
        if (rows.length === 1) table.remove(); else { row.remove(); placeCursor(rows.find(item => item !== row).children[0]); }
      } else if (action === 'remove-column') {
        if (row.children.length === 1) table.remove(); else { rows.forEach(item => item.children[column]?.remove()); placeCursor(row.children[0]); }
      }
    }
    field.dispatchEvent(new Event('input', {bubbles: true}));
  });

  // Texto final do documento no assistente (etapa 1).
  document.addEventListener('input', event => {
    const field = event.target.closest?.('.rich-field[data-wizard-final]');
    if (!field || typeof wizard === 'undefined') return;
    wizard.finalText = getRichFieldValue(field.id);
    wizard.finalTextTouched = true;
    if (typeof persistWizard === 'function') persistWizard();
  });

  // Padrao: texto final marcado apenas para portfolio (e se ja houver texto cadastrado).
  window.applyFinalTextDefault = function applyFinalTextDefault() {
    if (!wizard || wizard.finalTextTouched || wizard.databaseId || wizard.localReportId || wizard.readOnly) return;
    const configured = typeof configuredFinalText === 'function' ? configuredFinalText() : '';
    wizard.useFinalText = wizard.documentType === 'portfolio' && finalTextHasContent(configured);
    wizard.finalText = wizard.useFinalText ? configured : '';
  };

  window.syncWizardFinalTextUi = function syncWizardFinalTextUi() {
    const checkbox = document.getElementById('wizardUseFinalText');
    const box = document.getElementById('wizardFinalTextBox');
    if (!checkbox || !box) return;
    checkbox.checked = !!wizard.useFinalText;
    box.hidden = !wizard.useFinalText;
    setRichFieldValue('wizardFinalText', wizard.finalText || '');
  };

  window.wizardFinalTextFieldHtml = function wizardFinalTextFieldHtml() {
    const checked = !!wizard.useFinalText;
    return `<div class="field final-text-field">
      <label class="final-text-option"><input type="checkbox" id="wizardUseFinalText" ${checked ? 'checked' : ''} onchange="toggleWizardFinalText(this)"> Adicionar texto no final do documento</label>
      <div id="wizardFinalTextBox" ${checked ? '' : 'hidden'}>
        ${richFieldHtml('wizardFinalText', wizard.finalText || '', 'Texto que aparece no final do documento...', 'data-wizard-final="1"')}
        <small class="muted">Dica: escreva [NOME] onde quiser que apareça o nome do aluno ao finalizar o documento.</small>
      </div>
    </div>`;
  };

  window.toggleWizardFinalText = function toggleWizardFinalText(input) {
    wizard.useFinalText = !!input.checked;
    wizard.finalTextTouched = true;
    if (wizard.useFinalText && !finalTextHasContent(wizard.finalText)) {
      wizard.finalText = typeof configuredFinalText === 'function' ? configuredFinalText() : '';
    }
    syncWizardFinalTextUi();
    if (typeof persistWizard === 'function') persistWizard();
  };

  // Edicao do texto final na etapa de revisao.
  window.editFinalText = function editFinalText() {
    wizardOpen(`
      <p class="wizard-step">TEXTO FINAL</p>
      <h2 class="modal-title">Texto no final do documento</h2>
      <p class="modal-subtitle">Este texto vale só para este documento. Use [NOME] para o nome do aluno.</p>
      <div class="field">${richFieldHtml('wizardFinalTextEdit', wizard.finalText || (typeof configuredFinalText === 'function' ? configuredFinalText() : ''), 'Texto que aparece no final do documento...')}</div>
      <div class="form-actions">
        <button class="secondary" type="button" onclick="wizardReviewV2()">Cancelar</button>
        <button class="primary" type="button" onclick="saveFinalTextEdit()">Salvar texto final</button>
      </div>
    `);
  };

  window.saveFinalTextEdit = function saveFinalTextEdit() {
    wizard.finalText = getRichFieldValue('wizardFinalTextEdit');
    wizard.useFinalText = finalTextHasContent(wizard.finalText);
    wizard.finalTextTouched = true;
    if (typeof persistWizard === 'function') persistWizard();
    wizardReviewV2();
  };
})();
