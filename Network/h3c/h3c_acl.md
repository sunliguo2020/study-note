```
interface GigabitEthernet0/0
 port link-mode route
 description to_weifang
 firewall packet-filter 3100 inbound
 firewall packet-filter 3030 outbound
 ip address 50.1.12.2 255.255.255.252
 qos apply policy baimingdan inbound
#
```

```
firewall packet-filter 3100 inbound
```

配置入方向防火墙过滤规则。

解释：

```
firewall packet-filter 3100
```

调用编号为 **3100 的 ACL/防火墙规则**

```
inbound
```

表示：

进入该接口的数据包先经过检查。

方向：

```
外部网络
   |
   ↓
GigabitEthernet0/0
   ↓
路由器内部
```

例如：

外网访问路由器：

```
Internet ---> G0/0 ---> LAN
```

会匹配 3100。

------

```
firewall packet-filter 3030 outbound
```

配置出方向过滤规则。

方向：

```
LAN
 |
 ↓
路由器
 |
 ↓
G0/0
 |
 ↓
Internet
```

出去的数据包经过 ACL 3030 检查。

```
interface GigabitEthernet0/0
 firewall packet-filter 3100 inbound
 firewall packet-filter 3030 outbound
 ip address 50.1.12.2 255.255.255.252
```

可以确定：

-  **进入 G0/0 的流量 → 先经过 ACL 3100** 
-  **从 G0/0 出去的流量 → 经过 ACL 3030** 

也就是说：

```
              外部/潍坊方向
                    |
                    |
             G0/0 50.1.12.2
                    |
          入方向 ACL 3100
                    |
              路由器内部
                    |
          出方向 ACL 3030
                    |
              外部网络
```



## 一、先把接口 ACL 逻辑彻底讲清楚（H3C 防火墙包过滤方向）

```
interface GigabitEthernet0/0
 port link-mode route          # 三层路由口
 description to_weifang
 firewall packet-filter 3100 inbound   # 入方向过滤：**从潍坊方向进来的流量**走ACL 3100
 firewall packet-filter 3030 outbound  # 出方向过滤：**去往潍坊方向发出的流量**走ACL 3030
 ip address 50.1.12.2 255.255.255.252
```

### 方向通俗翻译（非常关键，很多人搞反）

假设：本端内网 = 10.14.0.0/16、20.1.20.0/24；对端潍坊 = 50.1.12.1 对端网关

1. **inbound 3100** 数据包：**对端潍坊 → 本端内网**，进 G0/0 口，匹配 ACL 3100 也就是：**10.14.101.x 主动访问 20.1.20.147 这条流量，属于 inbound，由 ACL 3100 控制**
2. **outbound 3030** 数据包：**本端内网 → 对端潍坊**，从 G0/0 口发出去，匹配 ACL 3030 也就是：**20.1.20.147 访问 10.14 服务器，回程应答流量 outbound 走 3030**

------

## 二、对应你刚才发的那一大段 ACL 是哪个？

你粘贴的一长串 rule 0~251 这整套 **就是接口 inbound 绑定的 ACL 3100**

```
firewall packet-filter 3100 inbound
```