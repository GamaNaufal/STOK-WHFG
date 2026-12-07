import { parseCount, checkRows } from './export-delivery/document-parser.mjs';
import {attachSuggestions} from './components/search-suggestions.mjs';
import {createSurfaceMotion, animateCue} from '../../public/js/ui-motion.js';
import {createCustomerReference} from './export-delivery/customer-reference.mjs';

const page=document.getElementById('delivery-plan-editor');
if(page) {
    const initial=JSON.parse(document.getElementById('plan-bootstrap').textContent);
    const byId=id=>document.getElementById(id);
    const form=byId('delivery-plan-form'),body=byId('plan-items'),template=byId('plan-row-template');
    const planCode=byId('plan-code'),customer=byId('plan-customer'),deadline=byId('plan-deadline'),sourceType=byId('plan-source-type'),sourceName=byId('plan-source-name');
    const customerId=byId('plan-customer-id'),customerSource=byId('plan-customer-source');
    const generalName=byId('plan-general-customer-name');
    const reserveCustomer=byId('plan-reserve-customer'),reserveGeneral=byId('plan-reserve-general');
    const stockSourceHelp=byId('plan-stock-source-help');
    const customerCatalog=JSON.parse(byId('plan-customer-bootstrap')?.textContent ?? '[]');
    const customerReference=createCustomerReference({input:customer,idInput:customerId,sourceInput:customerSource,
        status:byId('plan-customer-match'),catalog:customerCatalog,onChange:()=>refresh(),
        lookup:page.dataset.customerMatchUrl ? async (name,{signal})=>{
            const url=new URL(page.dataset.customerMatchUrl,document.baseURI);url.searchParams.set('q',name);
            const response=await fetch(url,{signal,headers:{Accept:'application/json'}});
            if(!response.ok)throw new Error('Customer belum dapat diperiksa.');
            return response.json();
        } : null});
    const reviewed=byId('plan-reviewed'),reviewPanel=byId('plan-review'),save=byId('plan-save');
    const status=byId('plan-import-status');
    const statusMessage=status.querySelector('[data-import-message]'),statusIcon=status.querySelector('[data-import-icon]');
    const excelPanel=createSurfaceMotion(byId('plan-excel-panel'));
    let importMotion=false;
    document.addEventListener('keydown',()=>{importMotion=false;},true);
    const format=n=>Number(n).toLocaleString('id-ID');
    let busy=false,undo=null,dirty=false,submitting=false,confirmingGeneral=false;
    const rows=()=>[...body.querySelectorAll('tr')].map(tr=>({
        part_number:tr.querySelector('.plan-part').value.trim(),
        pcs_quantity:tr.querySelector('.plan-quantity').value,
    }));
    const announce=(text,error=false,success=false)=>{
        statusMessage.textContent=text;status.classList.toggle('is-error',error);
        status.classList.toggle('is-success',success);statusIcon.hidden=!success;
        animateCue(statusIcon,{animate:success&&importMotion});
    };
    let importWarnings=[];
    const displayWarnings=warnings=>{
        importWarnings=Array.isArray(warnings)?warnings:[];
        const list=byId('plan-warning-list');list.replaceChildren();
        importWarnings.forEach(message=>{const item=document.createElement('li');item.textContent=message;list.append(item);});
        byId('plan-import-warnings').hidden=importWarnings.length===0;
    };
    const refresh=()=>{
        const data=checkRows(rows(),initial.parts,initial.snapshots);
        [...body.children].forEach((tr,i)=>{
            const part=tr.querySelector('.plan-part'),qty=tr.querySelector('.plan-quantity'),result=data.rows[i];
            part.name='items['+i+'][part_number]';qty.name='items['+i+'][pcs_quantity]';
            const expected=tr.querySelector('.plan-expected-part');
            expected.name='items['+i+'][expected_part_setting_id]';expected.value=result.partSettingId ?? '';
            const mapping=tr.querySelector('.plan-part-mapping');
            mapping.textContent=result.scanPartNumber ? 'Label / scan: '+result.scanPartNumber : '';
            part.setAttribute('aria-label','Nomor part baris '+(i+1));qty.setAttribute('aria-label','Jumlah PCS baris '+(i+1));
            tr.querySelector('.plan-row-number').textContent=i+1;
            tr.querySelector('.plan-capacity').textContent=result.capacity ? format(result.capacity) : '—';
            tr.querySelector('.plan-boxes').textContent=result.boxes===null ? '—' : format(result.boxes)+(result.notFullPcs ? ' · termasuk 1 Not Full '+format(result.notFullPcs)+' PCS' : '');
            tr.querySelector('.plan-boxes').classList.toggle('text-warning-emphasis',Boolean(result.notFullPcs));
            const error=tr.querySelector('.plan-row-error');error.id='plan-row-error-'+i;
            error.textContent=tr.dataset.touched==='1' ? result.error : '';
            part.setAttribute('aria-describedby',error.id);qty.setAttribute('aria-describedby',error.id);
            part.setCustomValidity(result.error && !result.partKnown ? result.error : '');
            qty.setCustomValidity(result.error && result.partKnown ? result.error : '');
        });
        byId('plan-row-count').textContent=data.rows.length;
        byId('plan-total-pcs').textContent=data.valid ? format(data.totalPcs) : '—';
        byId('plan-total-boxes').textContent=data.valid ? format(data.totalBoxes) : '—';
        reviewPanel.hidden=sourceType.value==='manual';reviewed.required=sourceType.value!=='manual';
        const stockScope=customerReference.stockScope;
        if(reserveCustomer){
            reserveCustomer.disabled=stockScope!=='master';
            if(stockScope==='general' || stockScope==='legacy')reserveCustomer.checked=false;

            let message='Box Customer tersedia setelah nama terhubung ke Master Customer.';
            if(stockScope==='master'){
                if(reserveCustomer.checked && reserveGeneral.checked)message='Sistem memakai Box Customer dulu, lalu Box Umum untuk kekurangannya.';
                else if(reserveGeneral.checked)message='Sistem hanya memakai Box Umum.';
                else if(reserveCustomer.checked)message='Sistem hanya memakai Box Customer tujuan.';
                else message='Sumber bawaan memakai Box Customer tujuan.';
            }else if(stockScope==='general' || stockScope==='legacy'){
                message='Delivery Customer Umum memakai Box Umum.';
            }
            if(stockSourceHelp.textContent!==message)stockSourceHelp.textContent=message;
        }
        const customerCanSave=['master','legacy','general'].includes(stockScope);
        save.disabled=submitting || busy || !data.valid || !planCode.value.trim() || !customerCanSave || (reviewed.required && !reviewed.checked);
        if(!submitting)save.textContent='Simpan rencana';
        byId('plan-add-item').disabled=busy || data.rows.length>=500;
    };
    const addRow=(row={},touched=false)=>{
        const fragment=template.content.cloneNode(true),tr=fragment.querySelector('tr');
        tr.querySelector('.plan-part').value=row.part_number ?? '';
        const quantity=parseCount(row.pcs_quantity);
        tr.querySelector('.plan-quantity').value=quantity ?? (row.pcs_quantity ?? '');
        tr.dataset.touched=touched ? '1':'0';body.append(fragment);
        attachSuggestions(tr.querySelector('.plan-part'), {options: initial.parts.flatMap(part => [...new Set([
            part.part_number, ...(part.document_numbers ?? []).map(alias => alias.document_number),
        ])].map(code => ({value:code,label:code,detail:'Label: '+part.part_number+' · '+Number(part.qty_box).toLocaleString('id-ID')+' PCS / box'})))});
    };
    const setBusy=value=>{
        busy=value;
        for(const id of ['plan-read-excel','plan-excel-file']) byId(id).disabled=value;
        form.setAttribute('aria-busy',String(value));
        refresh();
    };
    const capture=()=>({plan_code:planCode.value,...customerReference.capture(),delivery_deadline:deadline.value,items:rows(),source_type:sourceType.value,source_name:sourceName.value,reviewed:reviewed.checked,warnings:[...importWarnings],
        reserve_customer_stock:reserveCustomer?.checked, reserve_general_stock:reserveGeneral?.checked});
    const apply=(data,type,name)=>{
        undo=capture();
        planCode.value=data.plan_code ?? '';
        customerReference.applyImport(data);
        if(data.delivery_deadline) deadline.value=data.delivery_deadline;
        body.replaceChildren();data.items.forEach(row=>addRow(row,true));
        sourceType.value=type;sourceName.value=String(name).slice(0,255);reviewed.checked=false;dirty=true;
        byId('plan-undo-import').hidden=false;
        displayWarnings(data.warnings);
        refresh();
        announce(data.items.length+' baris dibaca. Cocokkan kode rencana, semua baris, customer dan tanggal dengan dokumen sumber.',false,true);
    };
    body.addEventListener('input',event=>{
        const tr=event.target.closest('tr');if(!tr)return;
        tr.dataset.touched='1';dirty=true;
        if(sourceType.value!=='manual')reviewed.checked=false;
        refresh();
    });
    body.addEventListener('click',event=>{
        const button=event.target.closest('.plan-remove');if(!button || busy)return;
        button.closest('tr').remove();if(!body.children.length)addRow();
        dirty=true;if(sourceType.value!=='manual')reviewed.checked=false;refresh();
    });
    byId('plan-add-item').addEventListener('click',()=>{
        if(body.children.length>=500)return;
        addRow();dirty=true;reviewed.checked=false;refresh();body.lastElementChild.querySelector('.plan-part').focus();
    });
    [planCode,customer,deadline].forEach(input=>input.addEventListener('input',()=>{dirty=true;if(sourceType.value!=='manual')reviewed.checked=false;refresh();}));
    customer.addEventListener('input',()=>{
        if(generalName)generalName.value='';
        customerReference.sync({edited:true,lookupMissing:true});
    });
    customer.addEventListener('change',()=>customerReference.sync({edited:true,lookupMissing:true,immediate:true}));
    for(const checkbox of [reserveCustomer,reserveGeneral]){
        checkbox?.addEventListener('change',()=>{dirty=true;refresh();});
    }
    reviewed.addEventListener('change',refresh);
    byId('plan-undo-import').addEventListener('click',()=>{
        if(!undo)return;planCode.value=undo.plan_code;deadline.value=undo.delivery_deadline;
        if(reserveCustomer){
            reserveCustomer.checked=undo.reserve_customer_stock;
            reserveGeneral.checked=undo.reserve_general_stock;
        }
        customerReference.restore(undo);
        body.replaceChildren();undo.items.forEach(row=>addRow(row,true));
        sourceType.value=undo.source_type;sourceName.value=undo.source_name;reviewed.checked=undo.reviewed;
        displayWarnings(undo.warnings);
        undo=null;byId('plan-undo-import').hidden=true;announce('Hasil impor dibatalkan.');refresh();
    });
    document.querySelectorAll('[data-input-mode]').forEach(button=>button.addEventListener('click',event=>{
        document.querySelectorAll('[data-input-mode]').forEach(item=>{
            const active=item===button;item.classList.toggle('is-selected',active);item.setAttribute('aria-pressed',String(active));
        });
        excelPanel.setVisible(button.dataset.inputMode==='excel',{animate:event.detail>0});
    }));
    byId('plan-read-excel').addEventListener('click',async event=>{
        importMotion=event.detail>0;
        const file=byId('plan-excel-file').files[0];
        if(!file)return announce('Pilih file Excel terlebih dahulu.',true);
        if(file.size>5*1024*1024)return announce('Maksimal ukuran Excel 5 MB.',true);
        setBusy(true);announce('Membaca file Excel…');
        try {
            const data=new FormData();data.append('file',file);
            const response=await fetch(page.dataset.importUrl,{method:'POST',body:data,headers:{
                Accept:'application/json','X-CSRF-TOKEN':form.querySelector('[name="_token"]').value,
            }});
            if(response.status===419)throw new Error('Sesi berakhir. Muat ulang halaman sebelum mengimpor.');
            const result=await response.json();
            if(!response.ok)throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || 'File Excel belum dapat dibaca.');
            apply(result,'excel',file.name);
        } catch(error){announce(error.message || 'File Excel belum dapat dibaca.',true);}
        finally{setBusy(false);}
    });
    form.addEventListener('submit',async event=>{
        if(submitting || confirmingGeneral){event.preventDefault();return;}
        customerReference.sync();
        refresh();if(save.disabled || !form.reportValidity()){event.preventDefault();return;}
        const customerName=customer.value.trim();
        if(generalName && customerReference.stockScope==='general' && generalName.value!==customerName){
            event.preventDefault();
            confirmingGeneral=true;
            try {
                const result=await Swal.fire({
                    title:'Gunakan Stok Umum?',
                    text:'Nama “'+customerName+'” belum terdaftar di Master Customer. Nama penerima akan tetap disimpan dan delivery ini mengambil box dari stok Umum.',
                    icon:'warning',showCancelButton:true,focusCancel:true,confirmButtonColor:'#0C7779',
                    confirmButtonText:'Lanjutkan Sebagai Customer Umum',cancelButtonText:'Periksa Nama',
                });
                if(result.isConfirmed && customer.value.trim()===customerName && customerReference.stockScope==='general'){
                    generalName.value=customerName;
                }else{
                    customer.focus();
                }
            }finally{
                confirmingGeneral=false;
            }
            if(generalName.value===customerName)form.requestSubmit();
            return;
        }
        if(generalName && customerReference.stockScope!=='general')generalName.value='';
        submitting=true;save.disabled=true;save.textContent='Menyimpan…';form.setAttribute('aria-busy','true');
    });
    window.addEventListener('pageshow',()=>{submitting=false;save.textContent='Simpan rencana';form.setAttribute('aria-busy',String(busy));customerReference.sync({lookupMissing:true,immediate:true});refresh();});
    window.addEventListener('beforeunload',event=>{if(dirty&&!submitting){event.preventDefault();event.returnValue='';}});
    initial.rows.forEach(row=>addRow(row,Boolean(row.part_number)));
    customerReference.sync({edited:customer.value!==customer.defaultValue,lookupMissing:true,immediate:true});
    refresh();
}
