'use strict';

const finiteChart = document.querySelector('[data-finite-chart]');
const finiteMove = document.querySelector('form[action="/?action=move-finite-slot"]');
if (finiteChart && finiteMove) {
    finiteChart.addEventListener('dragstart', event => {
        const operation = event.target.closest('[data-operation]');
        if (operation && event.dataTransfer) {
            event.dataTransfer.setData('application/x-finite-operation', operation.dataset.operation);
            event.dataTransfer.effectAllowed = 'move';
        }
    });
    finiteChart.addEventListener('dragover', event => {
        if (event.target.closest('[data-machine][data-at]') && event.dataTransfer?.types.includes('application/x-finite-operation')) {
            event.preventDefault();
        }
    });
    finiteChart.addEventListener('drop', event => {
        const target = event.target.closest('[data-machine][data-at]');
        const operation = event.dataTransfer?.getData('application/x-finite-operation');
        if (!target || !operation) return;
        event.preventDefault();
        finiteMove.elements.namedItem('operation').value = operation;
        finiteMove.elements.namedItem('machine').value = target.dataset.machine;
        finiteMove.elements.namedItem('starts_at').value = target.dataset.at;
        finiteMove.requestSubmit();
    });
}

function renderBomComponents(components, on) {
    const list = document.createElement('ul');
    list.className = 'bom-tree-list';
    for (const component of components) {
        const row = document.createElement('li');
        const label = document.createElement('strong');
        label.textContent = component.code + ' · ' + component.name;
        const quantity = document.createElement('small');
        quantity.textContent = component.quantity;
        if (!component.branch_url) {
            row.append(label, quantity);
        } else {
            const branch = document.createElement('details');
            const summary = document.createElement('summary');
            const version = document.createElement('small');
            version.textContent = 'BOM #' + component.revision_id + ' · 生效 ' + component.effective_on;
            summary.append(label, quantity, version);
            const status = document.createElement('p');
            status.setAttribute('role', 'status');
            status.hidden = true;
            branch.append(summary, status);
            let loading = false;
            let loaded = false;
            branch.addEventListener('toggle', async () => {
                if (!branch.open || loading || loaded) return;
                loading = true;
                status.hidden = false;
                status.textContent = '正在读取下级组件…';
                try {
                    const response = await fetch(component.branch_url, {headers: {Accept: 'application/json'}});
                    if (!response.ok) throw new Error('BOM branch unavailable');
                    const {bom_tree: tree} = await response.json();
                    if (tree.revision_id !== component.revision_id || tree.on !== on) throw new Error('BOM branch changed');
                    branch.append(renderBomComponents(tree.components, on));
                    status.hidden = true;
                    loaded = true;
                } catch {
                    status.textContent = '无法读取下级组件。关闭后重新展开可重试。';
                } finally {
                    loading = false;
                }
            });
            row.append(branch);
        }
        list.append(row);
    }
    return list;
}

const bomTree = document.querySelector('[data-bom-tree]');
if (bomTree) {
    const tree = JSON.parse(bomTree.dataset.bomTree);
    bomTree.append(renderBomComponents(tree.components, tree.on));
    bomTree.hidden = false;
}

for (const preview of document.querySelectorAll('[data-selected-plan-lines]')) {
    const selection = preview.closest('form').querySelector('select[name="selected_line_ids[]"]');
    const status = preview.querySelector('[role="status"]');
    const list = preview.querySelector('ul');
    const showSelection = () => {
        const options = Array.from(selection.selectedOptions);
        status.textContent = options.length ? `本次选中 ${options.length} 条建议。` : '尚未选择建议行。';
        list.replaceChildren(...options.map(option => {
            const item = document.createElement('li');
            item.textContent = option.textContent;
            return item;
        }));
    };
    selection.addEventListener('change', showSelection);
    showSelection();
    preview.hidden = false;
}

for (const slider of document.querySelectorAll('input[type="range"]')) {
    const output = slider.parentElement.querySelector('output');
    if (output) {
        slider.addEventListener('input', () => { output.value = slider.value; });
    }
}

for (const group of document.querySelectorAll('[data-line-group]')) {
    const add = group.querySelector('[data-add-line]');
    const template = group.querySelector('[data-line]').cloneNode(true);
    let next = 1;

    function updateRemoveButtons() {
        const lines = group.querySelectorAll('[data-remove-line]');
        for (const button of lines) {
            button.hidden = lines.length === 1;
        }
    }

    add.hidden = false;
    add.addEventListener('click', () => {
        const line = template.cloneNode(true);
        for (const field of line.querySelectorAll('[name]')) {
            field.name = field.name.replace('[0]', '[' + next + ']');
        }
        next += 1;
        add.before(line);
        updateRemoveButtons();
        line.querySelector('[name]').focus();
    });

    group.addEventListener('click', (event) => {
        if (event.target.matches('[data-remove-line]') && group.querySelectorAll('[data-line]').length > 1) {
            event.target.closest('[data-line]').remove();
            updateRemoveButtons();
            add.focus();
        }
    });
}
