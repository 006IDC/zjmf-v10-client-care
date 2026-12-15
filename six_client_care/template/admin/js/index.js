(function () {
  'use strict';
  const copy = value => JSON.parse(JSON.stringify(value));
  function api(method, path, data) {
    const config = {method, url: '/six_client_care' + path};
    config[method === 'get' ? 'params' : 'data'] = data || {};
    return Axios(config).then(response => {
      const result = response.data;
      if (!result || Number(result.status) !== 200) throw new Error((result && result.msg) || '请求未完成');
      return result.data;
    }).catch(error => {
      const result = error.response ? error.response.data : error.data;
      throw new Error((result && result.msg) || error.message || '网络请求失败，请重试');
    });
  }
  function defaults(timezone) {
    const next = new Date(Date.now() + 5 * 60000);
    const parts = new Intl.DateTimeFormat('sv-SE', {timeZone: timezone, year:'numeric', month:'2-digit', day:'2-digit', hour:'2-digit', minute:'2-digit', hourCycle:'h23'}).formatToParts(next);
    const p = {}; parts.forEach(x => {p[x.type] = x.value;});
    return {title:'',channel:'inbox',interface_name:'',body:'',granularity:'client',
      filters:{client_ids:[],registered_from:'',registered_until:'',inactive_days:0,has_host:false,product_ids:[],group_ids:[],module_names:[],host_statuses:['Active']},
      schedule:{kind:'once',start_date:p.year+'-'+p.month+'-'+p.day,end_date:'',time:p.hour+':'+p.minute,timezone,weekdays:[1],month_day:1,interval_days:1,dispatch_window_minutes:60}};
  }
  const columns = (...pairs) => pairs.map(([colKey,title,width])=>({colKey,title,width}));
  let mounted = false;
  function mount() {
    const root = document.getElementById('six-care-app');
    if (mounted || !root || !document.getElementById('content')) return;
    mounted = true;
    if (typeof Vue === 'undefined' || typeof Axios === 'undefined') {
      document.getElementById('six-care-app').removeAttribute('v-cloak');
      document.getElementById('six-care-app').textContent = '页面依赖加载失败，请刷新页面。';
      return;
    }
    new Vue({
      el:'#content',
      components:{comConfig,comPagination},
      data() {return {
        linkVisible:false,linkUrl:'',linkError:'',question:'',questionTitle:'请确认操作',
        ruleColumns:columns(['title','通知标题',205],['channel','渠道 / 接口',126],['cycle','周期',100],['next','下次执行',155],['status','状态 / 最近结果',136],['op','操作',320]),
        runColumns:columns(['batch','批次 / 规则'],['time','计划时间'],['status','状态'],['counts','结果统计'],['op','操作',120]),
        deliveryColumns:columns(['client','客户'],['contact','渠道地址'],['status','状态'],['reason','原因'],['finished','完成时间'],['read','站内信已读时间'],['op','操作',100]),
        previewColumns:columns(['client','客户'],['contact','联系方式'],['product','匹配产品'],['eligible','发送判断'],['op','内容样本']),
        view:'rules',error:'',notice:'',busy:false,loading:false,
        allowed:{view:false,manage:false,records:false,retry:false},
        channels:{inbox:'站内信',email:'邮件'},ruleStates:['draft','enabled','paused','ended','error'],
        kindLabels:{once:'仅一次',daily:'每天',weekly:'每周',monthly:'每月',interval:'每隔 N 天'},
        weekdays:[1,2,3,4,5,6,7].map((value,index)=>({value,label:['周一','周二','周三','周四','周五','周六','周日'][index]})),
        hostStates:[{value:'Active',label:'使用中'},{value:'Pending',label:'开通中'},{value:'Suspended',label:'已暂停'},{value:'Grace',label:'宽限期'}],
        query:{keywords:'',status:'',channel:'',page:1,limit:20},rules:[],ruleCount:0,ruleSequence:0,
        meta:{timezone:'UTC',live_delivery:false,interfaces:{email:[]},products:[],groups:[],modules:[],variables:[]},
        form:defaults('UTC'),editorSequence:0,syntheticResult:null,selectedVariable:'',channelDrafts:{},previousChannel:'inbox',
        clientSearch:'',clientOptions:[],clientTimer:null,clientSequence:0,
        previewData:null,previewLoading:false,previewRule:null,previewPage:1,previewFromEditor:false,previewSequence:0,
        recordRule:{},runs:[],runCount:0,runPage:1,recordsLoading:false,runSequence:0,selectedRun:null,deliveries:[],deliveryPage:1,deliveryCount:0,deliverySequence:0
      };},
      computed:{
        interfaces(){return this.meta.interfaces[this.form.channel] || [];},
        availableVariables(){
          const labels={system_website_name:'网站名称',system_website_url:'网站地址',client_username:'客户名称',client_company:'客户公司',client_id:'客户 ID',matched_product_count:'匹配产品数',product_name:'产品名称',product_id:'商品 ID',host_id:'产品实例 ID',product_due_time:'产品到期时间'};
          return this.meta.variables.filter(k=>this.form.granularity==='host'||!['product_name','product_id','host_id','product_due_time'].includes(k)).map(key=>({key,label:labels[key]||key}));
        }
      },
      mounted(){document.title='用户关怀';},
      async created(){
        try {this.meta=await api('get','/metadata');this.allowed=Object.fromEntries(Object.keys(this.allowed).map(key=>[key,Boolean(this.meta.permissions[key]) && this.$checkPermission('six_care_'+key)]));this.form=defaults(this.meta.timezone);await this.loadRules();}
        catch(e){this.error=e.message;}
      },
      beforeDestroy(){clearTimeout(this.clientTimer);},
      methods:{
        selectTab(tab){
          if(this.view===tab||this.busy)return;
          if(tab==='records'&&this.allowed.records)this.showRuns({id:0,title:'全部推送'});
          else if(tab==='rules')this.backToRules();
        },
        clientLookup(value){this.clientSearch=value;this.searchClients();},
        remoteFilter(){return true;},
        ask(message){
          if(this.question)return Promise.resolve(false);
          this.question=message;
          return new Promise(done=>{this.resolveQuestion=done;});
        },
        answer(ok){
          const done=this.resolveQuestion;
          this.resolveQuestion=null;this.question='';
          if(done)done(ok);
        },
        async syntheticTest(){
          this.syncBody();this.syntheticResult=null;this.error='';
          const seq=++this.editorSequence;
          try{
            const sample=await api('post','/synthetic',copy(this.form));
            if(seq===this.editorSequence)this.syntheticResult=sample;
          }catch(e){if(seq===this.editorSequence)this.error=e.message;}
        },
        async changeMode(){
          if(this.busy)return;
          const enabled=!this.meta.live_delivery;
          if(!await this.ask(enabled?'启用实际投递？仅以后新建的批次会真正发送，请先用指定客户的模拟规则核对名单与内容。':'改回模拟投递？待发送的实际批次将记录为模拟，不再发送。'))return;
          this.busy=true;this.error='';
          try{const result=await api('put','/mode',{live_delivery:enabled});this.meta.live_delivery=result.live_delivery;this.notice=enabled?'已启用实际投递。':'已切换为模拟投递。';}
          catch(e){this.error=e.message;}
          finally{this.busy=false;}
        },
        async loadRules(page){
          const seq=++this.ruleSequence,target=page||this.query.page;
          this.loading=true;this.error='';
          try{
            const r=await api('get','/rules',Object.assign({},this.query,{page:target}));
            if(seq!==this.ruleSequence)return false;
            const last=Math.max(1,Math.ceil(Number(r.count)/this.query.limit));
            if(target>last)return this.loadRules(last);
            this.rules=r.list;this.ruleCount=Number(r.count);this.query.page=target;
            return true;
          }catch(e){if(seq===this.ruleSequence)this.error=e.message;return false;}
          finally{if(seq===this.ruleSequence)this.loading=false;}
        },
        async turnRules(delta){
          if(this.loading)return;
          const next=this.query.page+delta;
          if(next<1||next>Math.ceil(this.ruleCount/this.query.limit))return;
          await this.loadRules(next);
        },
        async backToRules(){if(this.busy)return;if(this.view==='editor'&&!await this.ask('离开编辑页？尚未保存的修改将丢失。'))return;this.editorSequence++;this.view='rules';this.runSequence++;this.deliverySequence++;this.error='';this.previewSequence++;this.loadRules();},
        restoreEditor(){this.$nextTick(()=>{if(this.$refs.bodyEditor)this.$refs.bodyEditor.innerHTML=this.form.body;});},
        newRule(){this.editorSequence++;this.syntheticResult=null;this.form=defaults(this.meta.timezone);this.channelDrafts={};this.previousChannel='inbox';this.error='';this.notice='';this.clientOptions=[];this.clientSearch='';this.view='editor';this.restoreEditor();this.searchClients();},
        async edit(id){
          const seq=++this.editorSequence;this.error='';
          try{
            const r=await api('get','/rules/'+id);
            if(seq!==this.editorSequence||this.view!=='rules')return;
            const base=defaults(this.meta.timezone);
            this.form=Object.assign(base,r,{filters:Object.assign(base.filters,r.filters),schedule:Object.assign(base.schedule,r.schedule)});
            this.previousChannel=r.channel;this.channelDrafts={};this.syntheticResult=null;this.clientOptions=[];
            this.notice=this.needsAuthorization(r)?'此历史规则已暂停。请核对目标客户、内容和时间；保存后由当前管理员负责授权，再启用推送。':'';
            this.view='editor';this.clientSearch='';this.restoreEditor();this.searchClients();
          }catch(e){if(seq===this.editorSequence&&this.view==='rules')this.error=e.message;}
        },
        changeChannel(){
          this.channelDrafts[this.previousChannel]={body:this.form.body,interface_name:this.form.interface_name};
          Object.assign(this.form,this.channelDrafts[this.form.channel]||{body:'',interface_name:''});
          this.previousChannel=this.form.channel;this.restoreEditor();
        },
        syncBody(){if(this.$refs.bodyEditor)this.form.body=this.$refs.bodyEditor.innerHTML;},
        richCommand(command){if(!this.$refs.bodyEditor)return;this.$refs.bodyEditor.focus();document.execCommand(command,false,null);this.syncBody();},
        addLink(){
          const selected=window.getSelection();
          if(!selected.rangeCount||selected.isCollapsed||!this.$refs.bodyEditor.contains(selected.getRangeAt(0).commonAncestorContainer)){
            this.$message.info('请先选中需要加链接的文字');return;
          }
          this.linkRange=selected.getRangeAt(0).cloneRange();
          this.linkUrl='';this.linkError='';this.linkVisible=true;
        },
        applyLink(){
          const url=this.linkUrl.trim();
          if(!/^(https?:\/\/|mailto:)/i.test(url)){this.linkError='链接必须以 https://、http:// 或 mailto: 开头';return;}
          this.linkVisible=false;
          const editor=this.$refs.bodyEditor,range=this.linkRange;
          if(!editor||!range||!editor.contains(range.commonAncestorContainer))return;
          editor.focus();
          const selected=window.getSelection();selected.removeAllRanges();selected.addRange(range);
          document.execCommand('createLink',false,url);this.syncBody();this.linkRange=null;
        },
        insertVariable(){if(!this.selectedVariable||!this.$refs.bodyEditor)return;this.$refs.bodyEditor.focus();document.execCommand('insertText',false,'@var('+this.selectedVariable+')');this.syncBody();},
        pasteText(event){event.preventDefault();document.execCommand('insertText',false,event.clipboardData.getData('text/plain'));this.syncBody();},
        searchClients(){clearTimeout(this.clientTimer);const seq=++this.clientSequence;this.clientTimer=setTimeout(async()=>{try{const r=await api('get','/clients',{keywords:this.clientSearch,ids:this.form.filters.client_ids});if(seq===this.clientSequence)this.clientOptions=r.list;}catch(e){if(seq===this.clientSequence)this.error=e.message;}},250);},
        async save(enable){
          if(this.busy)return;this.syncBody();this.busy=true;this.error='';
          try{
            const data=copy(this.form);data.enable=enable;
            if(enable){const p=await api('post','/preview',data);if(!await this.ask(this.deliverySummary(data)+'。\n预计 '+p.total_clients+' 位客户、'+p.eligible_messages+' 条可发送消息。\n下次执行：'+(p.next_times.length?this.formatTime(p.next_times[0]):'无未来执行时间')+'\n确认保存并启用？'))return;}
            await api(data.id?'put':'post',data.id?'/rules/'+data.id:'/rules',data);
            this.notice=enable?'推送已启用。':'规则已保存，当前未启用。';this.view='rules';await this.loadRules();
          }catch(e){this.error=e.message;}finally{this.busy=false;}
        },
        async toggle(row){
          if(this.busy)return;this.busy=true;this.error='';
          try{if(this.needsAuthorization(row)){await this.edit(row.id);return;}const status=row.status==='enabled'?'paused':'enabled';let message='停用后将取消尚未开始发送的消息。已进入发送中的请求无法撤回。';
            if(status==='enabled'){const p=await api('post','/preview',row);message=this.deliverySummary(row)+'。预计 '+p.total_clients+' 位客户、'+p.eligible_messages+' 条可发送消息。下次执行：'+(p.next_times.length?this.formatTime(p.next_times[0]):'无未来执行时间');}
            if(!await this.ask(message+'\n确认'+(status==='enabled'?'启用':'停用')+'？'))return;
            await api('put','/rules/'+row.id+'/status',{version:row.version,status});this.notice=status==='enabled'?'推送已启用。':'推送已停用。';await this.loadRules();
          }catch(e){this.error=e.message;}finally{this.busy=false;}
        },
        async removeRule(row){if(this.busy||!await this.ask('删除“'+row.title+'”？尚未开始的消息会取消，已有消息和历史记录保留。'))return;this.busy=true;this.error='';try{await api('delete','/rules/'+row.id,{version:row.version});this.notice='推送规则已删除。';await this.loadRules();}catch(e){this.error=e.message;}finally{this.busy=false;}},
        openPreview(row){this.previewRule=copy(row);this.previewPage=1;this.previewFromEditor=false;this.previewData=null;this.view='preview';this.loadPreview();},
        previewEditor(){this.syncBody();this.previewRule=copy(this.form);this.previewPage=1;this.previewFromEditor=true;this.previewData=null;this.view='preview';this.loadPreview();},
        async loadPreview(sample,page=this.previewPage){
          const seq=++this.previewSequence;
          this.previewLoading=true;this.error='';
          try{
            const data=Object.assign(copy(this.previewRule),{page,limit:20},sample||{});
            const result=await api('post','/preview',data);
            if(seq!==this.previewSequence)return;
            const last=Math.max(1,Math.ceil(result.total_messages/20));
            if(page>last)return this.loadPreview(null,last);
            result.list.forEach((r,i)=>{r.previewId=[r.client_id,r.host_id,i].join('-');});this.previewData=result;this.previewPage=page;
          }catch(e){if(seq===this.previewSequence)this.error=e.message;}
          finally{if(seq===this.previewSequence)this.previewLoading=false;}
        },
        sample(c){this.loadPreview({sample_client_id:c.client_id,sample_host_id:c.host_id});},
        returnEditor(){this.previewSequence++;this.view='editor';this.error='';this.restoreEditor();},
        showRuns(row){this.editorSequence++;this.recordRule=row;this.selectedRun=null;this.deliverySequence++;this.deliveries=[];this.deliveryCount=0;this.runs=[];this.runCount=0;this.runPage=1;this.view='records';this.loadRuns();},
        async loadRuns(target){
          const seq=++this.runSequence,ruleId=this.recordRule.id,page=target||this.runPage;
          this.recordsLoading=true;this.error='';
          try{
            const r=await api('get','/runs',{rule_id:ruleId,page,limit:20});
            if(seq!==this.runSequence||ruleId!==this.recordRule.id)return false;
            const last=Math.max(1,Math.ceil(Number(r.count)/20));
            if(page>last)return this.loadRuns(last);
            this.runs=r.list;this.runCount=Number(r.count);this.runPage=page;return true;
          }catch(e){if(seq===this.runSequence)this.error=e.message;return false;}
          finally{if(seq===this.runSequence)this.recordsLoading=false;}
        },
        async turnRuns(delta){
          if(this.recordsLoading)return;
          const next=this.runPage+delta;
          if(next<1||next>Math.ceil(this.runCount/20))return;
          await this.loadRuns(next);
        },
        showDeliveries(run){
          this.selectedRun=run;this.deliveryPage=1;this.deliveries=[];this.deliveryCount=0;
          return this.loadDeliveries();
        },
        async loadDeliveries(target){
          const run=this.selectedRun;if(!run)return false;
          const seq=++this.deliverySequence,page=target||this.deliveryPage;
          this.error='';
          try{
            const r=await api('get','/deliveries',{run_id:run.id,page,limit:20});
            if(seq!==this.deliverySequence||!this.selectedRun||this.selectedRun.id!==run.id)return false;
            const last=Math.max(1,Math.ceil(Number(r.count)/20));
            if(page>last)return this.loadDeliveries(last);
            this.deliveries=r.list;this.deliveryCount=Number(r.count);this.deliveryPage=page;return true;
          }catch(e){if(seq===this.deliverySequence&&this.selectedRun&&this.selectedRun.id===run.id)this.error=e.message;return false;}
        },
        async turnDeliveries(delta){
          const next=this.deliveryPage+delta;
          if(next<1||next>Math.ceil(this.deliveryCount/20))return;
          await this.loadDeliveries(next);
        },
        async retry(d){if(this.busy||!this.selectedRun||Number(d.run_id)!==Number(this.selectedRun.id)||!this.deliveries.some(row=>Number(row.id)===Number(d.id))||!await this.ask('重新检查客户资格并重试该条明确未发送的消息？'))return;this.busy=true;this.error='';try{await api('post','/deliveries/'+d.id+'/retry');this.notice='已加入待发送队列。';await this.loadDeliveries();await this.loadRuns();}catch(e){this.error=e.message;}finally{this.busy=false;}},
        formatTime(value){if(!Number(value))return '—';return new Intl.DateTimeFormat('zh-CN',{timeZone:this.meta.timezone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).format(new Date(Number(value)*1000));},
        needsAuthorization(row){return !!row.id&&(!row.authorization||!Number(row.authorization.admin_id));},
        stateLabel(s){return ({draft:'草稿',enabled:'已启用',paused:'已停用',ended:'已结束',error:'配置异常',building:'生成名单中',ready:'发送处理中',missed:'超时跳过',cancelled:'已取消',done:'已完成',pending:'待发送',sending:'发送中',inbox:'已写入站内信',simulated:'已模拟',accepted:'接口已受理',failed:'发送前失败',skipped:'已跳过',unknown:'结果未知'})[s]||s;},
        countsText(counts){return Object.keys(counts||{}).map(s=>this.stateLabel(s)+' '+counts[s]).join(' · ')||'暂无消息';},
        needsHost(r){
          const f=r.filters;
          return r.granularity==='host'||!!(Number(f.has_host)||f.product_ids.length||f.group_ids.length||f.module_names.length);
        },
        audienceSummary(r){
          const f=r.filters, text=[];
          if(f.client_ids.length)text.push(f.client_ids.length+' 位指定客户');
          if(f.group_ids.length)text.push(f.group_ids.length+' 个商品分组');
          if(f.product_ids.length)text.push(f.product_ids.length+' 个商品');
          if(f.module_names.length)text.push(f.module_names.length+' 个模块接口');
          if(f.inactive_days)text.push('至少 '+f.inactive_days+' 天未登录');
          if(f.registered_from||f.registered_until)text.push((f.registered_from||'不限')+' 至 '+(f.registered_until||'不限')+' 注册');
          if(this.needsHost(r)){
            const statuses=this.hostStates.filter(s=>(f.host_statuses||[]).includes(s.value));
            text.push('须持有匹配产品（'+(statuses.map(s=>s.label).join('、')||'请选择状态')+'）');
          }
          return (text.join('，')||'全部正常客户')+' · '+(r.granularity==='host'?'每个匹配产品一条':'每位客户一条');
        },
        deliverySummary(r){
          return (this.meta.live_delivery?'实际投递':'模拟投递')+' · '+this.channels[r.channel]+' · '+this.audienceSummary(r);
        }
      }
    });
  }
  if(document.readyState==='complete')mount();else {const previousOnload=window.onload;window.onload=function(event){mount();if(typeof previousOnload==='function')previousOnload.call(window,event);};}
})();
