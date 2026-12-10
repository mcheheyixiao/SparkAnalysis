(function (window) {
  'use strict';

  function esc(str) {
    return window.SparkApp ? window.SparkApp.esc(str) : String(str || '');
  }

  function sanitizeUrl(url) {
    var trimmed = String(url || '').trim();
    if (/^https?:\/\//i.test(trimmed) || trimmed.indexOf('/') === 0) {
      return trimmed;
    }
    return '#';
  }

  function renderInline(text) {
    var tokens = [];
    var escaped = esc(text);

    // Protect inline code spans before bold/italic/link replacements
    escaped = escaped.replace(/`([^`]+)`/g, function (_, code) {
      var idx = tokens.length;
      tokens.push('<code>' + code + '</code>');
      return '\u0000CODE' + idx + '\u0000';
    });

    escaped = escaped.replace(/\[([^\]]+)\]\(([^)]+)\)/g, function (_, label, href) {
      var safeHref = sanitizeUrl(href.replace(/&amp;/g, '&'));
      return '<a href="' + esc(safeHref) + '" target="_blank" rel="noopener noreferrer">' + label + '</a>';
    });

    escaped = escaped.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    escaped = escaped.replace(/\*(.+?)\*/g, '<em>$1</em>');

    return escaped.replace(/\u0000CODE(\d+)\u0000/g, function (_, idx) {
      return tokens[parseInt(idx, 10)] || '';
    });
  }

  function renderTable(lines) {
    if (lines.length < 2) return '';
    function splitRow(row) {
      var trimmed = row.trim().replace(/^\|/, '').replace(/\|$/, '');
      return trimmed.split('|').map(function (c) { return c.trim(); });
    }
    var headers = splitRow(lines[0]);
    var bodyRows = lines.slice(2).map(splitRow);
    var html = '<div class="table-scroll"><table class="mc-table"><thead><tr>' +
      headers.map(function (h) { return '<th>' + renderInline(h) + '</th>'; }).join('') +
      '</tr></thead><tbody>';
    bodyRows.forEach(function (cols) {
      html += '<tr>' + cols.map(function (c) { return '<td>' + renderInline(c) + '</td>'; }).join('') + '</tr>';
    });
    html += '</tbody></table></div>';
    return html;
  }

  function render(markdown) {
    var src = String(markdown || '').replace(/\r\n/g, '\n').replace(/\r/g, '\n');
    if (!src.trim()) return '<p class="empty-tip">暂无 Markdown 报告正文。</p>';

    var lines = src.split('\n');
    var out = [];
    var i = 0;

    while (i < lines.length) {
      var line = lines[i];

      if (/^```/.test(line.trim())) {
        var lang = line.trim().slice(3).trim();
        var codeLines = [];
        i++;
        while (i < lines.length && !/^```/.test(lines[i].trim())) {
          codeLines.push(lines[i]);
          i++;
        }
        var codeText = codeLines.join('\n');
        var codeEsc = esc(codeText);
        out.push(
          '<div class="md-code-block">' +
            '<button type="button" class="md-copy-btn" data-md-copy="' + codeEsc + '">复制</button>' +
            '<pre><code' + (lang ? ' data-lang="' + esc(lang) + '"' : '') + '>' + codeEsc + '</code></pre>' +
          '</div>'
        );
        i++;
        continue;
      }

      if (!line.trim()) {
        i++;
        continue;
      }

      if (/^---+$/.test(line.trim())) {
        out.push('<hr />');
        i++;
        continue;
      }

      var hMatch = line.match(/^(#{1,4})\s+(.+)$/);
      if (hMatch) {
        var level = hMatch[1].length;
        out.push('<h' + level + '>' + renderInline(hMatch[2]) + '</h' + level + '>');
        i++;
        continue;
      }

      if (/^>\s?/.test(line)) {
        var quoteLines = [];
        while (i < lines.length && /^>\s?/.test(lines[i])) {
          quoteLines.push(renderInline(lines[i].replace(/^>\s?/, '')));
          i++;
        }
        out.push('<blockquote>' + quoteLines.join('<br />') + '</blockquote>');
        continue;
      }

      if (
        line.indexOf('|') !== -1 &&
        i + 1 < lines.length &&
        /^\s*\|?\s*:?-{2,}:?\s*(\|\s*:?-{2,}:?\s*)+\|?\s*$/.test(lines[i + 1])
      ) {
        var tblLines = [line, lines[i + 1]];
        i += 2;
        while (i < lines.length && lines[i].indexOf('|') !== -1 && lines[i].trim() !== '') {
          tblLines.push(lines[i]);
          i++;
        }
        out.push(renderTable(tblLines));
        continue;
      }

      if (/^\s*[-*]\s+/.test(line)) {
        var ulItems = [];
        while (i < lines.length && /^\s*[-*]\s+/.test(lines[i])) {
          ulItems.push('<li>' + renderInline(lines[i].replace(/^\s*[-*]\s+/, '')) + '</li>');
          i++;
        }
        out.push('<ul>' + ulItems.join('') + '</ul>');
        continue;
      }

      if (/^\s*\d+\.\s+/.test(line)) {
        var olItems = [];
        while (i < lines.length && /^\s*\d+\.\s+/.test(lines[i])) {
          olItems.push('<li>' + renderInline(lines[i].replace(/^\s*\d+\.\s+/, '')) + '</li>');
          i++;
        }
        out.push('<ol>' + olItems.join('') + '</ol>');
        continue;
      }

      var paraLines = [];
      while (
        i < lines.length &&
        lines[i].trim() !== '' &&
        !/^```/.test(lines[i].trim()) &&
        !/^(#{1,4})\s+/.test(lines[i]) &&
        !/^>\s?/.test(lines[i]) &&
        !/^\s*[-*]\s+/.test(lines[i]) &&
        !/^\s*\d+\.\s+/.test(lines[i]) &&
        !/^---+$/.test(lines[i].trim())
      ) {
        paraLines.push(renderInline(lines[i]));
        i++;
      }
      out.push('<p>' + paraLines.join('<br />') + '</p>');
    }

    return out.join('\n');
  }

  function bindCopyButtons(root) {
    if (!root || !window.SparkApp) return;
    window.SparkApp.qsa('[data-md-copy]', root).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var codeEl = btn.parentNode ? btn.parentNode.querySelector('pre code') : null;
        window.SparkApp.copyText(codeEl ? codeEl.textContent : '', '已复制代码块内容');
      });
    });
  }

  window.SparkMarkdown = {
    render: render,
    renderInline: renderInline,
    bindCopyButtons: bindCopyButtons
  };
})(window);
