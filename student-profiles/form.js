const kind=document.getElementById('kind');
function updateFields(){
  for(const key of ['role','company']){
    const field=kind.form.elements[key];
    field.closest('label').hidden=field.disabled=kind.value==='current';
    field.required=kind.value==='placed'||(kind.value==='intern'&&key==='role');
  }
}
kind.addEventListener('change',updateFields);
updateFields();
