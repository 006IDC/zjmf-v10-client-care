<?php
namespace addon\six_client_care\service;

class Schedule
{
    public static function normalize(array $input): array
    {
        $kind=$input['kind']??'';
        if(!in_array($kind,['once','daily','weekly','monthly','interval'],true)) throw new \InvalidArgumentException('推送周期无效');
        $start=$input['start_date']??'';$end=$input['end_date']??'';$time=$input['time']??'';
        if(!self::validDate($start)||($end!==''&&!self::validDate($end))) throw new \InvalidArgumentException('推送日期无效');
        if($end!==''&&$end<$start) throw new \InvalidArgumentException('结束日期不能早于开始日期');
        if(!is_string($time)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/',$time)) throw new \InvalidArgumentException('发送时间无效');
        $timezone=$input['timezone']??date_default_timezone_get();
        if(!is_string($timezone)||!in_array($timezone,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true)) throw new \InvalidArgumentException('时区无效');
        $window=$input['dispatch_window_minutes']??60;
        if(!is_int($window)||$window<5||$window>1440) throw new \InvalidArgumentException('投递时限须为5至1440分钟');
        $s=['kind'=>$kind,'start_date'=>$start,'end_date'=>$end,'time'=>$time,'timezone'=>$timezone,'dispatch_window_minutes'=>$window];
        if($kind==='weekly') {
            $days=$input['weekdays']??[];
            if(!is_array($days)||!$days||count($days)>7) throw new \InvalidArgumentException('请选择每周发送日');
            foreach($days as $day) if(!is_int($day)||$day<1||$day>7) throw new \InvalidArgumentException('每周发送日无效');
            $s['weekdays']=array_values(array_unique($days));sort($s['weekdays']);
        }
        if($kind==='monthly') {$d=$input['month_day']??0;if(!is_int($d)||$d<1||$d>31)throw new \InvalidArgumentException('每月日期须为1至31');$s['month_day']=$d;}
        if($kind==='interval') {$d=$input['interval_days']??0;if(!is_int($d)||$d<1||$d>365)throw new \InvalidArgumentException('间隔天数须为1至365');$s['interval_days']=$d;}
        return $s;
    }
    private static function validDate($value): bool
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$value))return false;
        [$y,$m,$d]=array_map('intval',explode('-',$value));return $y>=1970&&$y<=9998&&checkdate($m,$d,$y);
    }
    public static function next(array $schedule,int $after): ?int
    {
        $s=self::normalize($schedule);$tz=new \DateTimeZone($s['timezone']);
        $anchor=new \DateTimeImmutable($s['start_date'].' 00:00:00',$tz);
        $date=(new \DateTimeImmutable('@'.$after))->setTimezone($tz)->setTime(0,0);
        if($date<$anchor)$date=$anchor;
        if($s['kind']==='once')$date=$anchor;
        // A 365-day interval can land on a nonexistent DST wall time; skip that
        // occurrence and still find the following valid one.
        $horizon=$s['kind']==='interval'?731:366;
        for($i=0;$i<=$horizon;$i++) {
            $day=$date->format('Y-m-d');
            if($s['end_date']!==''&&$day>$s['end_date'])return null;
            $match=true;
            if($s['kind']==='weekly')$match=in_array((int)$date->format('N'),$s['weekdays'],true);
            if($s['kind']==='monthly')$match=(int)$date->format('j')===min($s['month_day'],(int)$date->format('t'));
            if($s['kind']==='interval')$match=((int)$anchor->diff($date)->format('%a'))%$s['interval_days']===0;
            if($match) {
                $candidate=new \DateTimeImmutable($day.' '.$s['time'].':00',$tz);
                // A nonexistent wall-clock time at a DST jump is skipped, never silently shifted.
                if($candidate->format('Y-m-d H:i')===$day.' '.$s['time']&&$candidate->getTimestamp()>$after)return $candidate->getTimestamp();
            }
            if($s['kind']==='once')return null;
            $date=$date->modify('+1 day');
        }
        return null;
    }
    public static function preview(array $schedule,int $after,int $count=3): array
    {
        if($count<1||$count>100)throw new \InvalidArgumentException('预览次数无效');
        $result=[];
        for($i=0;$i<$count;$i++){ $next=self::next($schedule,$after);if($next===null)break;$result[]=$next;$after=$next; }
        return $result;
    }
}
