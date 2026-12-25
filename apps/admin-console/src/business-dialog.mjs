
import {Modal,message} from 'antd';
import {createDialogService} from
 '../../shared-admin-ui/dialog-service.mjs';

const service=createDialogService(
 Modal,message
);

let pending=false;

async function ask(method,options){
 if(pending)return false;

 pending=true;

 try{
  return await service[method](options);
 }finally{
  pending=false;
 }
}

export const businessDialog={
 confirm:options=>ask('confirm',options),
 danger:options=>ask('danger',options),
 leave:options=>ask('leave',options),
 info:service.info
};
