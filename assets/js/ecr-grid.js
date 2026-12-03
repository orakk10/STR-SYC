/**
- assets/js/ecr-grid.js
- E-Class Record Interactive Grid & Real-time Transmutation Engine
 */

// 1. Core Transmutation Engine (Mirrors core/DepEdTransmutation.php)
const DepEdTransmutation = {
    // DepEd Order No. 15, s. 2026 (SY 2026-2027 Adjusted Transmutation Table)
    // Initial grades 70.00–100 map to 75–100; below 70.00 maps to 60–74.
    transmuteTable: [
        { min: 99.50, grade: 100 }, { min: 98.32, grade: 99 }, { min: 97.14, grade: 98 },
        { min: 95.96, grade: 97 },  { min: 94.78, grade: 96 }, { min: 93.60, grade: 95 },
        { min: 92.42, grade: 94 },  { min: 91.24, grade: 93 }, { min: 90.06, grade: 92 },
        { min: 88.88, grade: 91 },  { min: 87.70, grade: 90 }, { min: 86.52, grade: 89 },
        { min: 85.34, grade: 88 },  { min: 84.16, grade: 87 }, { min: 82.98, grade: 86 },
        { min: 81.80, grade: 85 },  { min: 80.62, grade: 84 }, { min: 79.44, grade: 83 },
        { min: 78.26, grade: 82 },  { min: 77.08, grade: 81 }, { min: 75.90, grade: 80 },
        { min: 74.72, grade: 79 },  { min: 73.54, grade: 78 }, { min: 72.36, grade: 77 },
        { min: 71.18, grade: 76 },  { min: 70.00, grade: 75 }, { min: 65.34, grade: 74 },
        { min: 60.67, grade: 73 },  { min: 56.01, grade: 72 }, { min: 51.34, grade: 71 },
        { min: 46.68, grade: 70 },  { min: 42.01, grade: 69 }, { min: 37.34, grade: 68 },
        { min: 32.68, grade: 67 },  { min: 28.01, grade: 66 }, { min: 23.34, grade: 65 },
        { min: 18.68, grade: 64 },  { min: 14.01, grade: 63 }, { min:  9.34, grade: 62 },
        { min:  4.67, grade: 61 },  { min:  0.00, grade: 60 }
    ],

    transmute(initialGrade) {
        const score = Math.round(parseFloat(initialGrade) * 100) / 100;
        if (Number.isNaN(score)) return 60;
        for (const row of this.transmuteTable) {
            if (score >= row.min) return row.grade;
        }
        return 60;
    },

    getLetterGrade(transmutedGrade, useShortCode = false) {
        const grade = parseInt(transmutedGrade, 10);
        if (grade >= 90) return 'O';
        if (grade >= 85) return 'VS';
        if (grade >= 80) return 'S';
        if (grade >= 75) return 'FS';
        return useShortCode ? 'DNM' : 'Did Not Meet Expectations';
    },

    getRemark(transmutedGrade) {
        return parseInt(transmutedGrade, 10) >= 75 ? 'Passed' : 'Failed';
    }
};

function resolveCurriculum(assignmentId) {
    const inputVal = document.getElementById('curriculum_type')?.value;
    const gridEl = assignmentId
        ? document.querySelector(`[data-assignment-id="${assignmentId}"]`)
        : null;
    const attrVal = gridEl?.dataset.curriculum || document.body?.dataset.curriculum;
    const raw = (inputVal || attrVal || 'strengthened').toLowerCase().trim();

    if (raw.includes('matatag') || raw.includes('legacy')) return 'matatag';
    return 'strengthened';
}

function resolveComponentWeights(curriculum) {
    const wwEl = document.getElementById('weight_ww');
    const ptEl = document.getElementById('weight_pt');
    const qaEl = document.getElementById('weight_qa');

    const defaults = curriculum === 'matatag'
        ? { WW: 0.30, PT: 0.50, QA: 0.20 }
        : { WW: 0.20, PT: 0.50, QA: 0.30 };

    const parseWeight = (el, fallback) => {
        if (!el || el.value === '') return fallback;
        const val = parseFloat(el.value);
        if (Number.isNaN(val)) return fallback;
        return val > 1 ? val / 100 : val;
    };

    return {
        WW: parseWeight(wwEl, defaults.WW),
        PT: parseWeight(ptEl, defaults.PT),
        QA: parseWeight(qaEl, defaults.QA)
    };
}

// 2. DOM Event Listeners & Grid Data Processing
document.addEventListener('DOMContentLoaded', () => {
    const assignmentId = document.getElementById('assignment_id')?.value;
    const activeTerm = document.getElementById('active_term')?.value || 'Term 1';
    const curriculum = resolveCurriculum(assignmentId);
    const draftStatus = document.getElementById('draftStatus');
    const saveDraftBtn = document.getElementById('saveDraftBtn');

    function markDraftUnsaved() {
        if (draftStatus) draftStatus.textContent = 'Unsaved draft changes';
    }

    const weights = resolveComponentWeights(curriculum);

    /**
- Recalculates Percentage Scores (PS), Weighted Scores (WS),
- Initial Grade, Transmuted Grade, and Descriptors for a student row.
     */
    function recalculateRow(row) {
        const categories = ['WW', 'PT', 'QA'];
        let initialGrade = 0;

        categories.forEach(cat => {
            let totalScore = 0;
            let totalHps = 0;

            row.querySelectorAll(`.score-input[data-category="${cat}"]`).forEach(input => {
                const componentId = input.dataset.componentId;
                const score = parseFloat(input.value) || 0;
                const hps = parseFloat(document.querySelector(`.hps-input[data-component-id="${componentId}"]`)?.value || 0);

                totalScore += score;
                totalHps += hps;
            });

            const ps = totalHps > 0 ? (totalScore / totalHps) * 100 : 0;
            const ws = ps * (weights[cat] || 0);
            initialGrade += ws;

            const psCell = row.querySelector(`.ps-cell[data-category="${cat}"]`);
            const wsCell = row.querySelector(`.ws-cell[data-category="${cat}"]`);

            if (psCell) psCell.textContent = ps.toFixed(2);
            if (wsCell) wsCell.textContent = ws.toFixed(2);
        });

        const transmuted = DepEdTransmutation.transmute(initialGrade);
        const descriptor = DepEdTransmutation.getLetterGrade(transmuted);
        const remark = DepEdTransmutation.getRemark(transmuted);

        const initCell = row.querySelector('.initial-grade-cell');
        const transCell = row.querySelector('.transmuted-grade-cell');
        const descCell = row.querySelector('.descriptor-cell');
        const remarkCell = row.querySelector('.remark-cell');

        if (initCell) initCell.textContent = initialGrade.toFixed(2);
        if (transCell) transCell.textContent = transmuted;
        if (descCell) descCell.textContent = descriptor;
        if (remarkCell) {
            remarkCell.textContent = remark;
            remarkCell.className = `remark-cell ${remark.toLowerCase()}`;
        }
    }

    // Move left-to-right across the row on Enter, wrapping to the next student row
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter') return;

        const currentInput = e.target.closest('.score-input');
        if (!currentInput || currentInput.readOnly || currentInput.disabled) return;

        e.preventDefault();

        const editableInputs = Array.from(
            document.querySelectorAll('.score-input:not([readonly]):not([disabled])')
        );
        const currentIndex = editableInputs.indexOf(currentInput);
        if (currentIndex === -1) return;

        const nextInput = editableInputs[(currentIndex + 1) % editableInputs.length];
        if (nextInput) {
            nextInput.focus();
            nextInput.select();
        }
    });

    // Attach real-time input listeners to all score fields
    document.querySelectorAll('.score-input').forEach(input => {
        input.addEventListener('input', (e) => {
            if (parseFloat(e.target.value) > 100) {
                e.target.value = '100';
            }
            const row = e.target.closest('tr');
            if (row) recalculateRow(row);
            markDraftUnsaved();
        });
    });

    document.querySelectorAll('.hps-input').forEach(input => {
        input.addEventListener('input', () => {
            if (parseFloat(input.value) > 100) {
                input.value = '100';
            }
            document.querySelectorAll('.student-row').forEach(recalculateRow);
        });
    });
    document.querySelectorAll('.student-row').forEach(recalculateRow);

    if (saveDraftBtn) {
        saveDraftBtn.addEventListener('click', async () => {
            saveDraftBtn.disabled = true;
            saveDraftBtn.textContent = 'Saving Draft...';
            if (draftStatus) draftStatus.textContent = 'Saving draft...';

            const payload = {
                assignment_id: parseInt(assignmentId, 10),
                term: activeTerm,
                curriculum,
                scores: []
            };

            document.querySelectorAll('.score-input').forEach(input => {
                if (input.value === '') return;
                payload.scores.push({
                    component_id: parseInt(input.dataset.componentId, 10),
                    student_id: parseInt(input.dataset.studentId, 10),
                    score: input.value
                });
            });

            try {
                const response = await fetch('../../api/faculty/save-ecr-draft.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const result = await response.json();
                if (response.ok && result.status === 'success') {
                    if (draftStatus) draftStatus.textContent = 'Draft saved just now.';
                } else {
                    const message = result.message || 'Unable to save the draft.';
                    if (draftStatus) draftStatus.textContent = 'Draft not saved.';
                    alert('Draft save failed: ' + message);
                }
            } catch (err) {
                console.error(err);
                if (draftStatus) draftStatus.textContent = 'Draft not saved.';
                alert('A network error occurred while saving the draft.');
            } finally {
                saveDraftBtn.disabled = false;
                saveDraftBtn.textContent = 'Save Draft';
            }
        });
    }

    // 3. Save Configuration Handler (api/faculty/save-ecr-input.php)
    const saveConfigBtn = document.getElementById('saveConfigBtn');
    if (saveConfigBtn) {
        const defaultConfigLabel = saveConfigBtn.textContent.trim() || 'Save HPS Setup';
        saveConfigBtn.addEventListener('click', async () => {
            saveConfigBtn.disabled = true;
            saveConfigBtn.textContent = 'Saving HPS...';

            const payload = {
                assignment_id: parseInt(assignmentId, 10),
                curriculum,
                components: []
            };

            document.querySelectorAll('.hps-input').forEach(input => {
                payload.components.push({
                    term: input.dataset.term || activeTerm,
                    category: input.dataset.category,
                    task_number: parseInt(input.dataset.taskNumber, 10),
                    highest_possible_score: parseFloat(input.value) || 0
                });
            });

            try {
                const response = await fetch('../../api/faculty/save-ecr-input.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });

                const result = await response.json();
                if (response.ok && result.status === 'success') {
                    alert(result.message);
                } else {
                    alert('Error: ' + result.message);
                }
            } catch (err) {
                console.error(err);
                alert('A network error occurred while saving component configuration.');
            } finally {
                saveConfigBtn.disabled = false;
                saveConfigBtn.textContent = defaultConfigLabel;
            }
        });
    }

    // 4. Save Student Scores & Term Summaries Handler (api/faculty/save-ecr-scores.php)
    const saveScoresBtn = document.getElementById('saveScoresBtn');
    if (saveScoresBtn) {
        saveScoresBtn.addEventListener('click', async () => {
            saveScoresBtn.disabled = true;
            saveScoresBtn.textContent = 'Saving Scores...';

            const payload = {
                assignment_id: parseInt(assignmentId, 10),
                term: activeTerm,
                curriculum,
                scores: [],
                summaries: []
            };

            // Aggregate raw score inputs
            document.querySelectorAll('.score-input').forEach(input => {
                const componentId = parseInt(input.dataset.componentId, 10);
                if (!Number.isInteger(componentId) || componentId <= 0) return;

                payload.scores.push({
                    component_id: componentId,
                    student_id: parseInt(input.dataset.studentId, 10),
                    score: parseFloat(input.value) || 0
                });
            });

            // Aggregate row initial grade summaries
            document.querySelectorAll('.student-row').forEach(row => {
                const studentId = parseInt(row.dataset.studentId, 10);
                const initialGrade = parseFloat(row.querySelector('.initial-grade-cell')?.textContent) || 0;

                const summaryItem = { student_id: studentId };

                if (activeTerm === 'Term 1') summaryItem.term1_initial = initialGrade;
                else if (activeTerm === 'Term 2') summaryItem.term2_initial = initialGrade;
                else if (activeTerm === 'Term 3') summaryItem.term3_initial = initialGrade;

                payload.summaries.push(summaryItem);
            });

            try {
                const response = await fetch('../../api/faculty/save-ecr-scores.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });

                const result = await response.json();
                if (response.ok && result.status === 'success') {
                    alert(result.message);
                    window.location.reload();
                } else {
                    alert('Save Failed: ' + result.message);
                    if (response.status === 409) window.location.reload();
                }
            } catch (err) {
                console.error(err);
                alert('A network error occurred while saving student scores.');
            } finally {
                saveScoresBtn.disabled = false;
                saveScoresBtn.textContent = 'Save ECR Scores';
            }
        });
    }
});