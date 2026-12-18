<?php
// Patient documents. Actions: list, upload, download, archive.  Files are private: always served through this script.
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');
const DOC_CATEGORIES = array('Prescription', 'Diagnostic Report', 'Laboratory Report', 'Medical Document', 'Doctor Attachment', 'Other');

function doc_or_fail($id) {
    $d = q_one('SELECT * FROM patient_documents WHERE id = ? AND archived_at IS NULL', 'i', array((int)$id));
    if (!$d) { fail('Document not found.', 404); }
    patient_or_fail($d['patient_id']);                     // same department / assignment rule as the patient record
    return $d;
}

switch ($action) {
case 'list':
    need_perm('documents.view');
    $p = patient_or_fail($_GET['patient_id'] ?? 0);
    json_out(array('ok' => true, 'categories' => DOC_CATEGORIES, 'documents' => q_all(
        'SELECT d.id, d.category, d.title, d.original_name, d.mime_type, d.file_size, d.uploaded_at, d.lab_request_id, u.full_name AS uploaded_by
         FROM patient_documents d JOIN users u ON u.id = d.uploaded_by WHERE d.patient_id = ? AND d.archived_at IS NULL ORDER BY d.id DESC', 'i', array($p['id']))));

case 'upload':
    need_post(); $u = need_perm('documents.upload');
    $p = patient_or_fail($_POST['patient_id'] ?? 0);
    $cat = $_POST['category'] ?? ''; $title = clean('title', 150);
    if (!in_array($cat, DOC_CATEGORIES, true)) { fail('Choose a document category.'); }
    if (mb_strlen($title) < 2) { fail('Enter a title for the document.'); }
    $lab = (int)($_POST['lab_request_id'] ?? 0);
    if ($lab && !q_one('SELECT id FROM lab_requests WHERE id = ? AND patient_id = ?', 'ii', array($lab, $p['id']))) { fail('That laboratory request does not belong to this patient.'); }
    list($stored, $mime, $size, $orig) = store_upload('file', document_types(), upload_limit_bytes(), 'uploads');
    try {
        $id = q_exec('INSERT INTO patient_documents (patient_id, category, title, original_name, stored_name, mime_type, file_size, uploaded_by, lab_request_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                     'isssssiii', array($p['id'], $cat, $title, $orig, $stored, $mime, $size, $u['id'], $lab ?: null))['id'];
    } catch (Throwable $e) { delete_stored_file('uploads', $stored); throw $e; }
    audit('document_uploaded', 'document', $id, $cat . ' for patient ' . $p['id']);
    json_out(array('ok' => true, 'id' => $id, 'message' => 'Document uploaded.'));

case 'download':
    need_perm('documents.view');
    $d = doc_or_fail($_GET['id'] ?? 0);
    audit('document_viewed', 'document', $d['id'], 'patient ' . $d['patient_id']);
    $inline = in_array($d['mime_type'], array('application/pdf', 'image/jpeg', 'image/png'), true) && ($_GET['download'] ?? '') !== '1';
    serve_file('uploads', $d['stored_name'], $d['mime_type'], $d['original_name'], $inline);

case 'archive':                                            // archived, not erased: the file and its record are kept
    need_post(); need_perm('documents.delete');
    $d = doc_or_fail($_POST['id'] ?? 0);
    q_exec('UPDATE patient_documents SET archived_at = NOW(), archived_by = ? WHERE id = ?', 'ii', array(me()['id'], $d['id']));
    audit('document_archived', 'document', $d['id'], $d['title']);
    json_out(array('ok' => true));
}
fail('Unknown action.', 400);
